<?php

declare(strict_types=1);

use App\Models\OAuthConnection;
use App\Support\OAuth\OAuthProviderRegistry;
use App\Support\OutboundUrl;
use App\Support\SystemContext;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleBusinessProfileClient;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

require_once __DIR__.'/gbp_bootstrap.php';

// The gbp tables are pre-migrated into the restored test DB by scripts/test-in-app.sh
// (committed, before pest) — the plugin's tables left the core schema dump on extraction.

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileClientTest.php
 * — GoogleBusinessProfileClient's four API groups + GbpSyncService::getFreshAccessToken.
 *
 * Only the namespace changed (GoogleBusinessProfile → VbGoogleBusinessProfile). The
 * client classes load via the PSR-4 autoloader in gbp_bootstrap.php; the token-refresh
 * cases seed a Connection into the pre-existing gbp tables (owner connection). All Google
 * HTTP is Http::fake()'d.
 */

/**
 * Seed an active connection backed by a core OAuthConnection grant with a valid
 * (non-expired) stored token (see gbpMakeConnection in gbp_bootstrap.php).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpClientConnection(array $overrides = []): Connection
{
    return gbpMakeConnection(pluginTestUser()->id, array_merge([
        'google_account_resource_name' => 'accounts/test-gbp',
        'google_account_id' => 'test-gbp',
    ], $overrides));
}

// ---------------------------------------------------------------------------
// GoogleBusinessProfileClient — the four API groups
// ---------------------------------------------------------------------------

it('lists accounts and returns the accounts array', function () {
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response([
            'accounts' => [['name' => 'accounts/123', 'accountName' => 'Main GBP Account']],
        ]),
    ]);

    $accounts = app(GoogleBusinessProfileClient::class)->listAccounts('token');

    expect($accounts)->toHaveCount(1)
        ->and($accounts[0]['name'])->toBe('accounts/123');

    Http::assertSent(fn ($request) => $request->url() === 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts'
        && $request->hasHeader('Authorization', 'Bearer token'));
});

it('returns an empty list when the accounts key is absent', function () {
    Http::fake(['mybusinessaccountmanagement.googleapis.com/*' => Http::response([])]);

    expect(app(GoogleBusinessProfileClient::class)->listAccounts('token'))->toBe([]);
});

it('retries account requests after a 429 with Retry-After: 0 then succeeds (2 sends)', function () {
    Http::fakeSequence('mybusinessaccountmanagement.googleapis.com/*')
        ->push(['error' => ['code' => 429, 'message' => 'Quota exceeded']], 429, ['Retry-After' => '0'])
        ->push(['accounts' => [['name' => 'accounts/123']]], 200);

    $accounts = app(GoogleBusinessProfileClient::class)->listAccounts('token');

    expect($accounts)->toHaveCount(1)
        ->and($accounts[0]['name'])->toBe('accounts/123');

    $sent = 0;
    Http::assertSent(function () use (&$sent) {
        $sent++;

        return true;
    });
    expect($sent)->toBe(2);
});

it('surfaces the Google error payload when retries are exhausted (3 sends)', function () {
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(
            ['error' => ['code' => 429, 'message' => 'Quota exceeded for account management API']],
            429,
            ['Retry-After' => '0'],
        ),
    ]);

    $threw = null;
    try {
        app(GoogleBusinessProfileClient::class)->listAccounts('token');
    } catch (RuntimeException $e) {
        $threw = $e;
    }

    expect($threw)->not->toBeNull()
        ->and($threw->getMessage())->toContain('HTTP 429')
        ->and($threw->getMessage())->toContain('Quota exceeded for account management API');

    $sent = 0;
    Http::assertSent(function () use (&$sent) {
        $sent++;

        return true;
    });
    expect($sent)->toBe(3);
});

it('does not retry a non-retryable status and throws immediately (1 send)', function () {
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(
            ['error' => ['message' => 'Bad request']],
            400,
        ),
    ]);

    expect(fn () => app(GoogleBusinessProfileClient::class)->listAccounts('token'))
        ->toThrow(RuntimeException::class, 'HTTP 400');

    $sent = 0;
    Http::assertSent(function () use (&$sent) {
        $sent++;

        return true;
    });
    expect($sent)->toBe(1);
});

it('lists locations with the readMask and pageSize=100', function () {
    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [['name' => 'locations/1', 'title' => 'Rooftop A']],
        ]),
    ]);

    $locations = app(GoogleBusinessProfileClient::class)->listLocations('token', 'accounts/123');

    expect($locations)->toHaveCount(1)
        ->and($locations[0]['title'])->toBe('Rooftop A');

    Http::assertSent(function ($request) {
        return str_starts_with($request->url(), 'https://mybusinessbusinessinformation.googleapis.com/v1/accounts/123/locations?')
            && str_contains($request->url(), 'readMask=name%2Ctitle%2CstoreCode%2CwebsiteUri%2CphoneNumbers%2CprimaryCategory%2CopenInfo')
            && str_contains($request->url(), 'pageSize=100');
    });
});

it('lists reviews for a location', function () {
    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response([
            'reviews' => [['name' => 'reviews/r1', 'starRating' => 'FIVE']],
        ]),
    ]);

    $reviews = app(GoogleBusinessProfileClient::class)->listReviews('token', 'acc1', 'loc1');

    expect($reviews)->toHaveCount(1);

    Http::assertSent(fn ($request) => $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/acc1/locations/loc1/reviews'
        && $request->method() === 'GET');
});

it('PUTs a review reply with the comment body', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['comment' => 'Thanks!'])]);

    $result = app(GoogleBusinessProfileClient::class)
        ->updateReviewReply('token', 'acc1', 'loc1', 'rev1', 'Thanks!');

    expect($result['comment'])->toBe('Thanks!');

    Http::assertSent(fn ($request) => $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/acc1/locations/loc1/reviews/rev1/reply'
        && $request->method() === 'PUT'
        && $request['comment'] === 'Thanks!');
});

it('DELETEs a review reply and returns void on 204', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(null, 204)]);

    app(GoogleBusinessProfileClient::class)->deleteReviewReply('token', 'acc1', 'loc1', 'rev1');

    Http::assertSent(fn ($request) => $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/acc1/locations/loc1/reviews/rev1/reply'
        && $request->method() === 'DELETE');
});

it('fetches multi daily metrics with repeated dailyMetrics and dailyRange params', function () {
    Http::fake([
        'businessprofileperformance.googleapis.com/*' => Http::response([
            'multiDailyMetricTimeSeries' => [['dailyMetric' => 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS']],
        ]),
    ]);

    $series = app(GoogleBusinessProfileClient::class)->fetchMultiDailyMetrics(
        'token',
        'locations/loc1',
        ['BUSINESS_IMPRESSIONS_DESKTOP_MAPS', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS'],
        ['year' => 2026, 'month' => 1, 'day' => 1],
        ['year' => 2026, 'month' => 1, 'day' => 31],
    );

    expect($series)->toHaveCount(1);

    Http::assertSent(function ($request) {
        $url = $request->url();

        return str_starts_with($url, 'https://businessprofileperformance.googleapis.com/v1/locations/loc1:fetchMultiDailyMetricsTimeSeries?')
            && str_contains($url, 'dailyMetrics=BUSINESS_IMPRESSIONS_DESKTOP_MAPS')
            && str_contains($url, 'dailyMetrics=BUSINESS_IMPRESSIONS_MOBILE_MAPS')
            && str_contains($url, 'dailyRange.startDate.year=2026')
            && str_contains($url, 'dailyRange.startDate.month=1')
            && str_contains($url, 'dailyRange.startDate.day=1')
            && str_contains($url, 'dailyRange.endDate.day=31');
    });
});

it('lists keyword impressions', function () {
    Http::fake([
        'businessprofileperformance.googleapis.com/*' => Http::response([
            'searchKeywordsCounts' => [['searchKeyword' => 'auto repair']],
        ]),
    ]);

    $counts = app(GoogleBusinessProfileClient::class)->listKeywordImpressions('token', 'locations/loc1');

    expect($counts)->toHaveCount(1);

    Http::assertSent(fn ($request) => $request->url() === 'https://businessprofileperformance.googleapis.com/v1/locations/loc1/searchkeywords/impressions/monthly');
});

it('parses account and location ids from resource names', function () {
    expect(GoogleBusinessProfileClient::parseAccountId('accounts/123'))->toBe('123')
        ->and(GoogleBusinessProfileClient::parseLocationId('accounts/123/locations/456'))->toBe('456')
        ->and(GoogleBusinessProfileClient::parseAccountId('bareName'))->toBe('bareName');
});

it('guards against SSRF-unsafe outbound URLs', function () {
    expect(fn () => OutboundUrl::assertSafe('https://127.0.0.1/x'))
        ->toThrow(InvalidArgumentException::class);
});

// ---------------------------------------------------------------------------
// GbpSyncService::getFreshAccessToken (delegates to core OAuthConnectionManager)
// ---------------------------------------------------------------------------

it('returns the grant\'s stored access token when not near expiry', function () {
    $connection = gbpClientConnection(); // grant token_expires_at is 1h out

    Http::fake(); // must NOT hit the token endpoint

    $token = app(GbpSyncService::class)->getFreshAccessToken($connection);

    expect($token)->toBe('ya29.stored');
    Http::assertNothingSent();
});

it('refreshes via the core manager and persists the token on the grant when expired', function () {
    // These service tests never boot the plugin, so register the provider the way
    // the ServiceProvider does — the manager resolves it from the registry.
    app(OAuthProviderRegistry::class)->register(new GoogleOAuthProvider);

    $connection = gbpClientConnection();
    OAuthConnection::withoutTenantScope()
        ->whereKey($connection->oauth_connection_id)
        ->update(['token_expires_at' => now()->subMinute()]);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3599,
            'refresh_token' => 'refreshed-refresh-token',
            'token_type' => 'Bearer',
        ]),
    ]);

    // The refresh records an oauth_token_refresh IntegrationRun in the grant's
    // tenant scope — bind a tenant context so BelongsToTenant can stamp it.
    $token = SystemContext::runAsTenant('rooftop', PLUGIN_TEST_TENANT,
        fn () => app(GbpSyncService::class)->getFreshAccessToken($connection->fresh()));

    expect($token)->toBe('refreshed-access-token');

    $fresh = OAuthConnection::withoutTenantScope()->findOrFail($connection->oauth_connection_id);
    expect($fresh->secrets['access_token'])->toBe('refreshed-access-token')
        ->and($fresh->secrets['refresh_token'])->toBe('refreshed-refresh-token')
        ->and($fresh->token_expires_at->getTimestamp())->toBeGreaterThan(now()->getTimestamp());

    Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === '1//stored'
        && $request['client_id'] === 'cid');
});

it('reuses the existing refresh token when the refresh response omits one', function () {
    app(OAuthProviderRegistry::class)->register(new GoogleOAuthProvider);

    $connection = gbpClientConnection();
    OAuthConnection::withoutTenantScope()
        ->whereKey($connection->oauth_connection_id)
        ->update(['token_expires_at' => now()->subMinute()]);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3599,
            'token_type' => 'Bearer',
        ]),
    ]);

    SystemContext::runAsTenant('rooftop', PLUGIN_TEST_TENANT,
        fn () => app(GbpSyncService::class)->getFreshAccessToken($connection->fresh()));

    $fresh = OAuthConnection::withoutTenantScope()->findOrFail($connection->oauth_connection_id);
    expect($fresh->secrets['refresh_token'])->toBe('1//stored');
});

it('throws when the connection is not active', function () {
    $connection = gbpClientConnection(['status' => 'revoked']);

    expect(fn () => app(GbpSyncService::class)->getFreshAccessToken($connection))
        ->toThrow(RuntimeException::class, 'not active');
});

it('throws when the connection has no OAuth grant', function () {
    $connection = gbpClientConnection(['oauth_connection_id' => null]);

    expect(fn () => app(GbpSyncService::class)->getFreshAccessToken($connection))
        ->toThrow(RuntimeException::class, 'no OAuth grant');
});
