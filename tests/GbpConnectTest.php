<?php

declare(strict_types=1);

use App\Support\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\OauthController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\OauthState;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileConnectTest.php.
 *
 * Task 8 deltas vs the in-tree original:
 *   1. The plugin is NOT in the app tree, so beforeEach installs + boots the signed
 *      artifact (gbpInstallSignedAndBoot) to make its routes live.
 *   2. getConnectPath moved out of the dead `dashboard/google-business-profile` web
 *      group into the enveloped session-api group as POST /api/v1/gbp/connect. On
 *      success it now returns App\Support\ApiResponse::success(['authorizeUrl' => …])
 *      (the ESM UI navigates via window.location.href) instead of redirect()->away();
 *      the non-rooftop and missing-credentials guards return ApiResponse::error(…, 422)
 *      instead of back()->withErrors(). Assertions adapted accordingly.
 *   3. The public OAuth callback path is product-stable
 *      (/integrations/google-business-profile/callback) but OauthController::DASHBOARD
 *      now points at the extracted view route
 *      (/dashboard/plugins/vb-google-business-profile/view), so every callback redirect
 *      lands there with the same query flags.
 *
 * Auth is a SESSION (actingAs → the `web` guard the session-api group resolves
 * through) — never a Bearer token. Every networked path is Http::fake()'d.
 */
beforeEach(function () {
    config()->set('services.gbp.client_id', 'cid');
    config()->set('services.gbp.client_secret', 'csecret');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');

    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/**
 * Seed an unconsumed, unexpired oauth_states row for PLUGIN_TEST_TENANT + $userId.
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpOauthState(string $userId, array $overrides = []): OauthState
{
    return OauthState::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'user_id' => $userId,
        'state' => 'state-token-abc',
        'code_verifier' => 'the-code-verifier',
        'redirect_uri' => 'http://localhost/integrations/google-business-profile/callback',
        'expires_at' => now()->addMinutes(10),
    ], $overrides));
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

it('returns an enveloped authorize URL and persists a 10-minute oauth_states row when credentials are configured', function () {
    $u = pluginTestUser();

    $response = $this->actingAs($u)->postJson('/api/v1/gbp/connect');

    $response->assertOk()->assertJson(['status' => 'success']);

    $authorizeUrl = (string) $response->json('data.authorizeUrl');
    expect($authorizeUrl)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?');

    $state = OauthState::withoutTenantScope()->firstOrFail();
    expect($state->tenant_type)->toBe('rooftop')
        ->and($state->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($state->user_id)->toBe($u->id)
        ->and($state->code_verifier)->not->toBeEmpty()
        ->and($state->consumed_at)->toBeNull()
        // expires_at ~10 minutes out (allow a small clock window).
        ->and($state->expires_at->getTimestamp())->toBeGreaterThan(now()->addMinutes(9)->getTimestamp())
        ->and($state->expires_at->getTimestamp())->toBeLessThanOrEqual(now()->addMinutes(10)->getTimestamp());

    // The authorize URL carries the same state token that was stored.
    expect($authorizeUrl)->toContain('state='.$state->state);
});

it('returns a 422 OAuth-configuration error envelope and persists no state when credentials are absent', function () {
    config()->set('services.gbp.client_id', '');
    config()->set('services.gbp.client_secret', '');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');

    $u = pluginTestUser();

    $response = $this->actingAs($u)->postJson('/api/v1/gbp/connect')
        ->assertStatus(422)
        ->assertJson(['status' => 'error']);

    expect((string) $response->json('error'))->toContain('OAuth configuration required');
    expect(OauthState::withoutTenantScope()->count())->toBe(0);
});

it('returns a 422 rooftop error envelope and persists no state when the active tenant is not a rooftop', function () {
    // The `.rooftop`-scoped connect permission never resolves at a group tenant, so
    // the HTTP gate can't reach this defensive branch — bind a non-rooftop tenant
    // context and invoke the controller directly to prove the guard returns the
    // enveloped 422 (1:1 with the in-tree back()->withErrors non-rooftop guard).
    $u = pluginTestUser();
    app()->instance(TenantContext::class, new TenantContext($u->id, 'group', PLUGIN_TEST_TENANT, ''));

    $response = app(OauthController::class)->getConnectPath(request());

    expect($response->getStatusCode())->toBe(422);
    $payload = $response->getData(true);
    expect($payload['status'])->toBe('error')
        ->and((string) $payload['error'])->toContain('must be linked to a rooftop');
    expect(OauthState::withoutTenantScope()->count())->toBe(0);
});

it('denies connect without the gbp.connect.rooftop permission', function () {
    // employee has gbp.reviews.read but not gbp.connect.rooftop.
    $viewer = pluginTestUser('employee');

    $this->actingAs($viewer)
        ->postJson('/api/v1/gbp/connect')
        ->assertForbidden();
});

// ── callback (GET /integrations/google-business-profile/callback) ──────────────

it('exchanges the code, discovers accounts, creates a connection, consumes the state and redirects connected=1 to the view route', function () {
    $u = pluginTestUser();
    $state = gbpOauthState($u->id);
    gbpCallbackFakes();

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?connected=1')
        ->toContain('connections=1');

    $connection = Connection::withoutTenantScope()->firstOrFail();
    expect($connection->tenant_type)->toBe('rooftop')
        ->and($connection->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($connection->google_account_id)->toBe('acc-1')
        ->and($connection->google_account_resource_name)->toBe('accounts/acc-1')
        ->and($connection->google_account_name)->toBe('Test Account')
        ->and($connection->status)->toBe('active')
        ->and($connection->connected_by)->toBe($u->id)
        // tokens are Crypt-encrypted at rest and decrypt back to the exchanged values.
        ->and(Crypt::decryptString($connection->access_token_encrypted))->toBe('ya29.access')
        ->and(Crypt::decryptString($connection->refresh_token_encrypted))->toBe('1//refresh')
        ->and($connection->granted_scopes_json)->toBe(['https://www.googleapis.com/auth/business.manage']);

    // The state row is now consumed and cannot be reused.
    $state->refresh();
    expect($state->consumed_at)->not->toBeNull();
});

it('still lands on connected=1 with locationSyncsFailed=1 but logs a structured per-account warning when the initial location sync throws', function () {
    // QOL row e: the per-connection initial location sync fails (business-info
    // endpoint 500s). The connect must still succeed (connected=1) and count the
    // failure, but a structured Log::warning identifying the failed account is
    // emitted so the silent failure is debuggable.
    $u = pluginTestUser();
    $state = gbpOauthState($u->id);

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

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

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

it('splits the succeeded/failed counts when one of several accounts fails its initial sync (row e)', function () {
    $u = pluginTestUser();
    $state = gbpOauthState($u->id);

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

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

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

it('redirects with invalid_oauth_state and creates no connection when the state is absent', function () {
    $u = pluginTestUser();
    gbpCallbackFakes();

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state=does-not-exist',
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?error=invalid_oauth_state');
    expect(Connection::withoutTenantScope()->count())->toBe(0);
    Http::assertNothingSent();
});

it('redirects with invalid_oauth_state when the state belongs to a different user', function () {
    $owner = pluginTestUser();
    $other = pluginTestUser();
    $state = gbpOauthState($owner->id);
    gbpCallbackFakes();

    $response = $this->actingAs($other)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('error=invalid_oauth_state');
    expect(Connection::withoutTenantScope()->count())->toBe(0);

    // Consume-first is single-use: a presented state token is burned even when the
    // user check then fails, so it can't be replayed by the rightful owner either.
    $state->refresh();
    expect($state->consumed_at)->not->toBeNull();
});

it('redirects with missing_refresh_token and creates no connection when the token response has no refresh_token', function () {
    $u = pluginTestUser();
    $state = gbpOauthState($u->id);
    gbpCallbackFakes(['refresh_token' => null]);

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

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

it('gracefully redirects to the view error page (not a 500) and creates no connection when the token exchange throws', function () {
    $u = pluginTestUser();
    $state = gbpOauthState($u->id);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $response = $this->actingAs($u)->get(
        '/integrations/google-business-profile/callback?code=auth-code&state='.$state->state,
    );

    $response->assertRedirect();
    expect($response->status())->toBe(302);
    expect($response->headers->get('Location'))
        ->toContain('/dashboard/plugins/vb-google-business-profile/view?error=');

    expect(Connection::withoutTenantScope()->count())->toBe(0);
});
