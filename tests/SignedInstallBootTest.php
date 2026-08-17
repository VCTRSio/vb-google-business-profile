<?php

declare(strict_types=1);

/**
 * THE proof: the shipping Google Business Profile plugin, packaged and SIGNED with
 * the real VCTRS first-party key, installs into the app, boots its server code,
 * serves an enveloped JSON route over HTTP, creates its schema — AND its public OAuth
 * callback completes a full round-trip (state → token exchange → account discovery →
 * connection row) under the state's tenant, with the connection invisible to another
 * tenant's session.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is mounted
 * read-only at env GBP_SRC; the keypair comes from env GBP_PRIV / GBP_PUB — never
 * hardcoded, never committed.
 *
 * NOTE on the cross-tenant assertion here: the callback write happens on the DEFAULT
 * (owner) connection inside the test's open transaction, so it is not visible to a
 * separate app_user session; the "tenant B cannot see it" check therefore exercises
 * the Eloquent tenant scope. The rigorous cross-tenant proof under app_user FORCE RLS
 * lives in GbpRlsIsolationTest (all 6 tables, both directions) and GbpCronTest (#18).
 */

use App\Models\OAuthAuthorizationRequest;
use App\Models\OAuthConnection;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use App\Support\SystemContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;

require_once __DIR__.'/gbp_bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-google-business-profile'));
});

it('installs the signed vb-google-business-profile, boots it, serves an enveloped route, creates its schema and completes an OAuth callback round-trip', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('GBP_PRIV'))->not->toBeFalse();
    expect(is_dir(gbpSrc()))->toBeTrue();

    // OAuth credentials the callback's token exchange resolves (config path; the live
    // host source is the GOOGLE_CLIENT_* env fallback — see docs/core-flags-*).
    config()->set('services.gbp.client_id', 'cid');
    config()->set('services.gbp.client_secret', 'csecret');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');

    $user = pluginTestUser();
    $ctx = gbpBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    gbpInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-google-business-profile')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-google-business-profile'))->toBeTrue();

    // Migrations ran: the five gbp tables exist, and the hand-rolled oauth_states
    // table is gone (dropped — PKCE state lives on core oauth_authorization_requests).
    foreach ([
        'google_business_profile_connections',
        'google_business_profile_locations',
        'google_business_profile_performance',
        'google_business_profile_reviews',
        'google_business_profile_sync_runs',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
    expect(Schema::hasTable('google_business_profile_oauth_states'))->toBeFalse();

    // A session-authed enveloped read route resolves (200 + {status:success}),
    // proving src/routes.php loaded — NOT the 404 the vb-native spike caught.
    $this->actingAs($user)
        ->getJson('/api/v1/gbp/connections')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    // ── OAUTH CALLBACK ROUND-TRIP PROOF ──────────────────────────────────────────
    // Seed a core OAuthConnection grant + a pending oauth_authorization_requests row
    // for tenant A (PLUGIN_TEST_TENANT) — the rows the connect endpoint would have
    // persisted via OAuthConnectionManager::beginAuthorization — fake the three
    // Google hosts the callback touches (token exchange → account discovery → the
    // initial empty location sync), then hit the PUBLIC callback and prove the
    // tokens land on the grant and a gbp connection referencing it is created
    // under tenant A, with the state row single-used.
    $oauth = OAuthConnection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'provider' => 'google',
        'client_id' => 'cid',
        'secrets' => ['client_secret' => 'csecret'],
        'scopes' => ['https://www.googleapis.com/auth/business.manage'],
        'status' => 'configuring',
    ]);
    OAuthAuthorizationRequest::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $oauth->id,
        'provider' => 'google',
        'state' => 'state-token-boot',
        'code_verifier' => 'the-code-verifier',
        'redirect_uri' => 'http://localhost/integrations/google-business-profile/callback',
        'expires_at' => now()->addMinutes(10),
    ]);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'ya29.access',
            'expires_in' => 3599,
            'refresh_token' => '1//refresh',
            'scope' => 'https://www.googleapis.com/auth/business.manage',
            'token_type' => 'Bearer',
        ]),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response([
            'accounts' => [['name' => 'accounts/acc-1', 'accountName' => 'Test Account']],
        ]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(['locations' => []]),
    ]);

    $response = $this->actingAs($user)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state=state-token-boot',
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?connected=1');

    // The exchanged tokens landed on the core grant (encrypted at rest by the
    // EncryptedJsonKeys cast) and it is now connected.
    $freshGrant = OAuthConnection::withoutTenantScope()->findOrFail($oauth->id);
    expect($freshGrant->status)->toBe('connected')
        ->and($freshGrant->secrets['access_token'])->toBe('ya29.access')
        ->and($freshGrant->secrets['refresh_token'])->toBe('1//refresh');

    // The thin gbp connection was created under tenant A, referencing the grant.
    $connection = Connection::withoutTenantScope()->firstOrFail();
    expect($connection->tenant_type)->toBe('rooftop')
        ->and($connection->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($connection->google_account_id)->toBe('acc-1')
        ->and($connection->status)->toBe('active')
        ->and($connection->connected_by)->toBe($user->id)
        ->and($connection->oauth_connection_id)->toBe($oauth->id);

    // The PKCE state row is now consumed (single-use — deleted).
    expect(OAuthAuthorizationRequest::withoutTenantScope()->where('state', 'state-token-boot')->exists())->toBeFalse();

    // Cross-tenant: tenant A's session sees the connection; a tenant-B session does not.
    $seenByA = SystemContext::runAsTenant('rooftop', PLUGIN_TEST_TENANT,
        fn () => Connection::query()->where('google_account_id', 'acc-1')->count());
    $seenByB = SystemContext::runAsTenant('rooftop', '22222222-2222-2222-2222-222222222222',
        fn () => Connection::query()->where('google_account_id', 'acc-1')->count());

    expect($seenByA)->toBe(1)
        ->and($seenByB)->toBe(0);
});
