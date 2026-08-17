<?php

declare(strict_types=1);

use App\Models\OAuthAuthorizationRequest;
use App\Models\OAuthConnection;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\OauthController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Connect + callback flow, fully routed through the core OAuth subsystem
 * (OAuthConnection + OAuthConnectionManager + oauth_authorization_requests PKCE
 * state — the hand-rolled GoogleOAuthClient/oauth_states machinery is gone).
 *
 * getConnectPath (POST /api/v1/gbp/connect, gated gbp.connect.rooftop) creates a
 * core OAuthConnection from the env-sourced BYOK credentials and returns the
 * manager-built authorize URL (+ Google's offline-access params) in the
 * ApiResponse envelope. The PUBLIC callback exchanges the code via
 * OAuthConnectionManager::handleCallback (tenant resolved from the persisted
 * auth-request row), then discovers accounts and creates one thin gbp Connection
 * per account referencing the grant.
 *
 * Auth is a SESSION (actingAs → the `web` guard) — never a Bearer token. Every
 * networked path is Http::fake()'d (Http::fake intercepts core's OutboundHttp).
 */
beforeEach(function () {
    config()->set('services.gbp.client_id', 'cid');
    config()->set('services.gbp.client_secret', 'csecret');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');

    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/**
 * Seed a core OAuthConnection grant (status=configuring) + a pending
 * OAuthAuthorizationRequest (state st-1) for PLUGIN_TEST_TENANT — the rows
 * beginAuthorization would have persisted. Returns the OAuthConnection.
 *
 * @param  array<string, mixed>  $requestOverrides
 */
function gbpGrantWithPendingAuth(array $requestOverrides = []): OAuthConnection
{
    $oauth = OAuthConnection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'provider' => 'google', 'client_id' => 'cid',
        'secrets' => ['client_secret' => 'csecret'],
        'scopes' => ['https://www.googleapis.com/auth/business.manage'], 'status' => 'configuring',
    ]);
    OAuthAuthorizationRequest::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $oauth->id, 'provider' => 'google',
        'state' => 'st-1', 'code_verifier' => str_repeat('v', 64),
        'redirect_uri' => url('/integrations/google-business-profile/callback'),
        'expires_at' => now()->addMinutes(10),
    ], $requestOverrides));

    return $oauth;
}

/**
 * Fake the three Google hosts the callback touches: token exchange (returns a
 * refresh_token by default), account discovery (one account), and the locations
 * list the initial sync hits (empty → the sync is a harmless no-op here).
 *
 * @param  array<string, mixed>  $tokenOverrides
 */
function gbpCallbackFakes(array $tokenOverrides = []): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(array_merge([
            'access_token' => 'ya29.access',
            'expires_in' => 3599,
            'refresh_token' => '1//refresh',
            'scope' => 'https://www.googleapis.com/auth/business.manage',
            'token_type' => 'Bearer',
        ], $tokenOverrides)),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response([
            'accounts' => [['name' => 'accounts/acc-1', 'accountName' => 'Test Account']],
        ]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(['locations' => []]),
    ]);
}

// ── getConnectPath (POST /api/v1/gbp/connect, can:gbp.connect.rooftop) ─────────

it('returns an enveloped authorize URL and persists a core OAuthConnection + PKCE auth request', function () {
    $u = pluginTestUser();

    $response = $this->actingAs($u)->postJson('/api/v1/gbp/connect');

    $response->assertOk()->assertJson(['status' => 'success']);

    $authorizeUrl = (string) $response->json('data.authorizeUrl');
    expect($authorizeUrl)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->toContain('access_type=offline')
        ->toContain('prompt=consent')
        ->toContain('include_granted_scopes=true')
        ->toContain('state=');

    // One core grant row, seeded from the env-sourced BYOK credentials.
    $oauth = OAuthConnection::withoutTenantScope()->where('provider', 'google')->firstOrFail();
    expect($oauth->tenant_type)->toBe('rooftop')
        ->and($oauth->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($oauth->client_id)->toBe('cid')
        ->and($oauth->status)->toBe('configuring');

    // One pending PKCE auth request whose state is carried by the authorize URL.
    $req = OAuthAuthorizationRequest::withoutTenantScope()->where('connection_id', $oauth->id)->firstOrFail();
    expect($req->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($req->code_verifier)->not->toBeEmpty()
        ->and($req->expires_at->getTimestamp())->toBeGreaterThan(now()->addMinutes(9)->getTimestamp());
    expect($authorizeUrl)->toContain('state='.$req->state);
});

it('returns a 422 OAuth-configuration error envelope and persists nothing when credentials are absent', function () {
    config()->set('services.gbp.client_id', '');
    config()->set('services.gbp.client_secret', '');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');

    $u = pluginTestUser();

    $response = $this->actingAs($u)->postJson('/api/v1/gbp/connect')
        ->assertStatus(422)
        ->assertJson(['status' => 'error']);

    expect((string) $response->json('error'))->toContain('OAuth configuration required');
    expect(OAuthConnection::withoutTenantScope()->where('provider', 'google')->count())->toBe(0);
    expect(OAuthAuthorizationRequest::withoutTenantScope()->where('provider', 'google')->count())->toBe(0);
});

it('returns a 422 rooftop error envelope and persists nothing when the active tenant is not a rooftop', function () {
    // The `.rooftop`-scoped connect permission never resolves at a group tenant, so
    // the HTTP gate can't reach this defensive branch — bind a non-rooftop tenant
    // context and invoke the controller directly to prove the guard returns the
    // enveloped 422.
    $u = pluginTestUser();
    app()->instance(TenantContext::class, new TenantContext($u->id, 'group', PLUGIN_TEST_TENANT, ''));

    $response = app(OauthController::class)->getConnectPath(request());

    expect($response->getStatusCode())->toBe(422);
    $payload = $response->getData(true);
    expect($payload['status'])->toBe('error')
        ->and((string) $payload['error'])->toContain('must be linked to a rooftop');
    expect(OAuthConnection::withoutTenantScope()->where('provider', 'google')->count())->toBe(0);
});

it('denies connect without the gbp.connect.rooftop permission', function () {
    // employee has gbp.reviews.read but not gbp.connect.rooftop.
    $viewer = pluginTestUser('employee');

    $this->actingAs($viewer)
        ->postJson('/api/v1/gbp/connect')
        ->assertForbidden();
});

// ── callback (GET /integrations/google-business-profile/callback) ──────────────

it('exchanges the code, stores tokens on the grant, and creates a gbp connection', function () {
    $u = pluginTestUser();
    $this->actingAs($u);

    $oauth = gbpGrantWithPendingAuth();
    gbpCallbackFakes();

    $response = $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1');

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?connected=1')
        ->toContain('connections=1');

    // Tokens landed on the core grant; state is now connected.
    $fresh = OAuthConnection::withoutTenantScope()->find($oauth->id);
    expect($fresh->status)->toBe('connected')
        ->and($fresh->secrets['access_token'])->toBe('ya29.access')
        ->and($fresh->secrets['refresh_token'])->toBe('1//refresh');

    // The PKCE state row is single-use — deleted after success.
    expect(OAuthAuthorizationRequest::withoutTenantScope()->where('state', 'st-1')->exists())->toBeFalse();

    // One thin gbp Connection per discovered account, referencing the grant.
    $conn = Connection::withoutTenantScope()->where('google_account_id', 'acc-1')->firstOrFail();
    expect($conn->oauth_connection_id)->toBe($oauth->id)
        ->and($conn->tenant_type)->toBe('rooftop')
        ->and($conn->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($conn->google_account_resource_name)->toBe('accounts/acc-1')
        ->and($conn->google_account_name)->toBe('Test Account')
        ->and($conn->status)->toBe('active')
        ->and($conn->connected_by)->toBe($u->id)
        ->and($conn->granted_scopes_json)->toBe(['https://www.googleapis.com/auth/business.manage']);
});

it('still lands on connected=1 with locationSyncsFailed=1 but logs a structured per-account warning when the initial location sync throws', function () {
    $u = pluginTestUser();
    $this->actingAs($u);

    gbpGrantWithPendingAuth();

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
        // The initial location sync fetch fails → syncLocations throws.
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(
            ['error' => ['message' => 'Backend error']],
            500,
            ['Retry-After' => '0'],
        ),
    ]);

    Log::spy();

    $response = $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1');

    // The connect contract is unchanged: connected=1, one connection, one failed sync.
    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?connected=1')
        ->toContain('connections=1')
        ->toContain('locationSyncsSucceeded=0')
        ->toContain('locationSyncsFailed=1');

    $connection = Connection::withoutTenantScope()->firstOrFail();

    // A structured per-account warning was logged, carrying the connection id.
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($connection): bool {
        return $context['connection_id'] === $connection->id
            && ($context['google_account_id'] ?? null) === 'acc-1'
            && array_key_exists('error', $context);
    })->once();
});

it('splits the succeeded/failed counts when one of several accounts fails its initial sync', function () {
    $u = pluginTestUser();
    $this->actingAs($u);

    gbpGrantWithPendingAuth();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'ya29.access',
            'expires_in' => 3599,
            'refresh_token' => '1//refresh',
            'scope' => 'https://www.googleapis.com/auth/business.manage',
            'token_type' => 'Bearer',
        ]),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response([
            'accounts' => [
                ['name' => 'accounts/acc-1', 'accountName' => 'Account One'],
                ['name' => 'accounts/acc-2', 'accountName' => 'Account Two'],
            ],
        ]),
        // acc-1 succeeds (empty list is a harmless no-op); acc-2 fails.
        'mybusinessbusinessinformation.googleapis.com/*accounts/acc-2/locations*' => Http::response(
            ['error' => ['message' => 'Backend error']],
            500,
            ['Retry-After' => '0'],
        ),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(['locations' => []]),
    ]);

    Log::spy();

    $response = $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1');

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?connected=1')
        ->toContain('connections=2')
        ->toContain('locationSyncsSucceeded=1')
        ->toContain('locationSyncsFailed=1');

    expect(Connection::withoutTenantScope()->count())->toBe(2);
    $failed = Connection::withoutTenantScope()->where('google_account_id', 'acc-2')->firstOrFail();

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($failed): bool {
        return $context['connection_id'] === $failed->id
            && ($context['google_account_id'] ?? null) === 'acc-2';
    })->once();
});

it('redirects with invalid_oauth_state and creates no connection when the state is unknown', function () {
    $u = pluginTestUser();
    gbpCallbackFakes();

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=abc&state=does-not-exist',
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?error=invalid_oauth_state');
    expect(Connection::withoutTenantScope()->count())->toBe(0);
    Http::assertNothingSent();
});

it('redirects with invalid_oauth_state when the auth request has expired', function () {
    $u = pluginTestUser();
    gbpGrantWithPendingAuth(['expires_at' => now()->subMinute()]);
    gbpCallbackFakes();

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=abc&state=st-1',
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('error=invalid_oauth_state');
    expect(Connection::withoutTenantScope()->count())->toBe(0);

    // The expired state row was burned (single-use, anti-replay).
    expect(OAuthAuthorizationRequest::withoutTenantScope()->where('state', 'st-1')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('redirects with missing_refresh_token and creates no connection when the token response has no refresh_token', function () {
    $u = pluginTestUser();
    $this->actingAs($u);

    gbpGrantWithPendingAuth();
    gbpCallbackFakes(['refresh_token' => null]);

    $response = $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('error=missing_refresh_token');
    expect(Connection::withoutTenantScope()->count())->toBe(0);
});

it('redirects with the provider error and creates no connection when Google returns an error param', function () {
    $u = pluginTestUser();

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?error=access_denied',
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?error=access_denied');
    expect(Connection::withoutTenantScope()->count())->toBe(0);
});

it('gracefully redirects to the view error page (not a 500) and creates no connection when the token exchange fails', function () {
    $u = pluginTestUser();
    $this->actingAs($u);

    gbpGrantWithPendingAuth();

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $response = $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1');

    $response->assertRedirect();
    expect($response->status())->toBe(302);
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?error=');

    expect(Connection::withoutTenantScope()->count())->toBe(0);
});
