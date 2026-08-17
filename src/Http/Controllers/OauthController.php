<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\OAuthConnection;
use App\Support\ApiResponse;
use App\Support\OAuth\OAuthConnectionManager;
use App\Support\OAuth\OAuthException;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleCredentials;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

/**
 * Google OAuth connect flow, fully routed through the core OAuth subsystem
 * (OAuthConnection storage + OAuthConnectionManager + oauth_authorization_requests
 * PKCE state). getConnectPath runs under the tenant context (gated
 * gbp.connect.rooftop); callback is a PUBLIC redirect target (web+auth, no tenant
 * middleware) — the tenant is resolved from the persisted auth-request row inside
 * handleCallback().
 */
class OauthController extends Controller
{
    private const DASHBOARD = '/dashboard/plugins/vb-google-business-profile/view';

    /**
     * Begin the connect flow: create a core OAuthConnection (env-sourced BYOK
     * credentials), build the authorize URL via the manager, and append Google's
     * offline-access params (the generic builder omits them). Returns the URL in
     * the ApiResponse envelope for the ESM UI to navigate to. Rooftop-only.
     */
    public function getConnectPath(Request $request): JsonResponse
    {
        $ctx = app(TenantContext::class);

        if ($ctx->activeTenantType() !== 'rooftop') {
            return ApiResponse::error(
                'Google Business Profile connections must be linked to a rooftop.',
                422,
            );
        }

        $creds = GoogleCredentials::resolve();
        if ($creds === null) {
            return ApiResponse::error(
                'OAuth configuration required — set Google Business Profile client credentials to connect a live account.',
                422,
            );
        }

        $redirectUri = url('/integrations/google-business-profile/callback');

        // Auto-stamped to the active rooftop by BelongsToTenant. secrets.client_secret
        // is encrypted at rest by the EncryptedJsonKeys cast.
        $connection = OAuthConnection::create([
            'provider' => GoogleOAuthProvider::KEY,
            'client_id' => $creds['clientId'],
            'secrets' => ['client_secret' => $creds['clientSecret']],
            'scopes' => [GoogleOAuthProvider::SCOPE],
            'status' => 'configuring',
        ]);

        $begun = app(OAuthConnectionManager::class)->beginAuthorization($connection, $redirectUri);

        // Google only issues a refresh_token with access_type=offline (and
        // prompt=consent to force re-issue); core's generic builder omits these.
        $authorizeUrl = $begun['url'].'&access_type=offline&prompt=consent&include_granted_scopes=true';

        return ApiResponse::success(['authorizeUrl' => $authorizeUrl]);
    }

    /**
     * Google's OAuth redirect target. Exchanges the code + stores tokens via
     * handleCallback (tenant resolved from the auth-request row), then discovers
     * the Google accounts and creates one thin gbp Connection per account, runs the
     * initial per-account location sync, and redirects to the dashboard.
     */
    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $error = (string) $request->query('error', '');

        if ($error !== '') {
            return redirect(self::DASHBOARD.'?error='.urlencode($error));
        }
        if ($code === '' || $state === '') {
            return redirect(self::DASHBOARD.'?error=missing_oauth_params');
        }

        try {
            $connection = app(OAuthConnectionManager::class)->handleCallback($state, $code);
        } catch (OAuthException) {
            // Expected / attacker-triggerable (bogus or expired state) — neutral redirect.
            return redirect(self::DASHBOARD.'?error=invalid_oauth_state');
        } catch (Throwable $e) {
            report($e);

            return redirect(self::DASHBOARD.'?error='.urlencode($e->getMessage() !== '' ? $e->getMessage() : 'oauth_callback_failed'));
        }

        // Discovery + the initial sync run in the grant's tenant scope so
        // BelongsToTenant stamps the gbp Connection rows correctly.
        return SystemContext::runAsTenant(
            $connection->tenant_type,
            $connection->tenant_id,
            function () use ($connection): RedirectResponse {
                if (empty($connection->secrets['refresh_token'] ?? null)) {
                    return redirect(self::DASHBOARD.'?error=missing_refresh_token');
                }

                try {
                    $sync = app(GbpSyncService::class);
                    $userId = (string) auth()->id();
                    $connections = $sync->createConnectionsForGrant($connection, $userId);

                    $succeeded = 0;
                    $failed = 0;
                    foreach ($connections as $c) {
                        try {
                            $sync->syncLocations($c, $userId);
                            $succeeded++;
                        } catch (Throwable $e) {
                            Log::warning('gbp: initial location sync failed for account', [
                                'connection_id' => $c->id,
                                'google_account_id' => $c->google_account_id,
                                'tenant_type' => $connection->tenant_type,
                                'tenant_id' => $connection->tenant_id,
                                'error' => $e->getMessage(),
                            ]);
                            $failed++;
                        }
                    }

                    return redirect(self::DASHBOARD.'?connected=1'
                        .'&connections='.count($connections)
                        .'&locationSyncsSucceeded='.$succeeded
                        .'&locationSyncsFailed='.$failed);
                } catch (Throwable $e) {
                    return redirect(self::DASHBOARD.'?error='.urlencode($e->getMessage() !== '' ? $e->getMessage() : 'oauth_callback_failed'));
                }
            },
        );
    }
}
