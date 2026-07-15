<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\OauthState;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleOAuthClient;

/**
 * Google OAuth connect flow for Google Business Profile.
 *
 * Ports router.ts::getConnectPath (124) as getConnectPath() and the Next.js
 * apps/web/.../callback/route.ts as callback(). getConnectPath runs under the
 * tenant context (web+auth+tenant, gated gbp.connect.rooftop); callback is a
 * PUBLIC redirect target — web+auth only, NO tenant middleware — that resolves
 * the tenant FROM the oauth_state row and performs its writes inside a
 * SystemContext::runAsTenant() so BelongsToTenant scopes the inserts.
 */
class OauthController extends Controller
{
    private const DASHBOARD = '/dashboard/plugins/vb-google-business-profile/view';

    /**
     * Begin the connect flow: build a PKCE authorize URL and persist a 10-minute
     * oauth_state, then return it in the ApiResponse envelope for the ESM UI to
     * navigate to (window.location.href = authorizeUrl) — the client-fetch analog
     * of the old redirect()->away() top-level navigation.
     *
     * Rooftop-only (router.ts:128). When credentials are unset we preserve the
     * stub UX — an "OAuth configuration required" error (now a 422 error envelope
     * surfaced inline) rather than a broken redirect to Google.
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

        $oauth = app(GoogleOAuthClient::class);

        if ($oauth->credentials() === null) {
            return ApiResponse::error(
                'OAuth configuration required — set Google Business Profile client credentials to connect a live account.',
                422,
            );
        }

        $state = $oauth->generateState();
        $verifier = $oauth->generatePkceVerifier();
        $challenge = $oauth->createPkceChallenge($verifier);
        $redirectUri = url('/integrations/google-business-profile/callback');

        // Written under the current tenant context — BelongsToTenant stamps the
        // active rooftop; the callback later resolves the tenant from this row.
        OauthState::query()->create([
            'user_id' => $ctx->userId(),
            'state' => $state,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
            'expires_at' => now()->addMinutes(10),
        ]);

        $authorizeUrl = $oauth->buildAuthorizeUrl([
            'redirectUri' => $redirectUri,
            'state' => $state,
            'codeChallenge' => $challenge,
        ]);

        return ApiResponse::success(['authorizeUrl' => $authorizeUrl]);
    }

    /**
     * Google's OAuth redirect target. Validates code/state, resolves the tenant
     * from the state row, exchanges the code, requires a refresh_token, discovers
     * accounts + creates a connection each, then runs the initial per-connection
     * location sync and redirects to the dashboard with query flags.
     *
     * Ports apps/web/src/app/api/integrations/google-business-profile/callback/route.ts.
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

        // Tenant is resolved FROM the state row (there is no tenant middleware on
        // this route). The row must be unconsumed + unexpired AND belong to the
        // authenticated user (mirrors core's callback user check).
        $oauthState = app(GbpSyncService::class)->consumeOauthState($state);

        if ($oauthState === null || $oauthState->user_id !== (string) auth()->id()) {
            return redirect(self::DASHBOARD.'?error=invalid_oauth_state');
        }

        // All writes are scoped to the state's tenant so BelongsToTenant stamps
        // the connections/locations correctly without an ambient tenant context.
        //
        // Outer catch (1:1 with core's callback try/catch): an unexpected throw
        // from exchangeCode()->throw() or the account-discovery HTTP calls must
        // land the browser on a graceful dashboard error redirect, NOT surface as
        // an unhandled 500 on this PUBLIC route. The early-return redirects above
        // (invalid_oauth_state / missing_refresh_token / missing_oauth_params) are
        // returned, not thrown, so they flow through untouched; the per-connection
        // syncLocations failures stay swallowed inside the closure.
        try {
            return SystemContext::runAsTenant(
                $oauthState->tenant_type,
                $oauthState->tenant_id,
                function () use ($oauthState, $code): RedirectResponse {
                    $oauth = app(GoogleOAuthClient::class);
                    $sync = app(GbpSyncService::class);

                    $tokenResponse = $oauth->exchangeCode([
                        'code' => $code,
                        'redirectUri' => $oauthState->redirect_uri,
                        'codeVerifier' => $oauthState->code_verifier,
                    ]);

                    // refresh_token is optional in the token response — a missing one
                    // (Google only issues it on the first consent) aborts the connect.
                    $refreshToken = $tokenResponse['refresh_token'] ?? '';
                    if ($refreshToken === '') {
                        return redirect(self::DASHBOARD.'?error=missing_refresh_token');
                    }

                    $expiresIn = $tokenResponse['expires_in'];
                    $scope = $tokenResponse['scope'] ?? '';

                    $connections = $sync->upsertConnections([
                        'tenantId' => $oauthState->tenant_id,
                        'tenantType' => $oauthState->tenant_type,
                        'userId' => $oauthState->user_id,
                        'accessToken' => $tokenResponse['access_token'],
                        'refreshToken' => $refreshToken,
                        'accessTokenExpiresAt' => $expiresIn > 0
                            ? now()->addSeconds($expiresIn)
                            : null,
                        'grantedScopes' => array_values(array_filter(
                            explode(' ', $scope),
                            static fn (string $s): bool => $s !== '',
                        )),
                    ]);

                    $succeeded = 0;
                    $failed = 0;

                    foreach ($connections as $connection) {
                        // A per-account initial location sync failure is swallowed and
                        // only counted (1:1 with core's Promise.allSettled) — it never
                        // fails the whole connect; the browser still lands on connected=1.
                        try {
                            $sync->syncLocations($connection, $oauthState->user_id);
                            $succeeded++;
                        } catch (Throwable $e) {
                            // QOL DIVERGENCE (core action-item row e): core's
                            // Promise.allSettled fan-out keeps only aggregate
                            // succeeded/failed COUNTS and discards each rejection's
                            // reason — you can't tell WHICH Google account failed or why.
                            // PHP emits a structured per-account Log::warning (house
                            // convention) identifying the connection + Google account +
                            // tenant so the silent failure is debuggable. The aggregate
                            // counts and the connected=1 redirect contract are unchanged;
                            // surfacing the failure list in the browser is deferred (UI).
                            Log::warning('gbp: initial location sync failed for account', [
                                'connection_id' => $connection->id,
                                'google_account_id' => $connection->google_account_id,
                                'google_account_resource_name' => $connection->google_account_resource_name,
                                'tenant_type' => $oauthState->tenant_type,
                                'tenant_id' => $oauthState->tenant_id,
                                'error' => $e->getMessage(),
                            ]);
                            $failed++;
                        }
                    }

                    return redirect(self::DASHBOARD.'?connected=1'
                        .'&connections='.count($connections)
                        .'&locationSyncsSucceeded='.$succeeded
                        .'&locationSyncsFailed='.$failed);
                },
            );
        } catch (Throwable $e) {
            $reason = $e->getMessage() !== '' ? $e->getMessage() : 'oauth_callback_failed';

            return redirect(self::DASHBOARD.'?error='.urlencode($reason));
        }
    }
}
