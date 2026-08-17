<?php

declare(strict_types=1);

use App\Plugins\PluginManifest;
use App\Support\Rls\TenantGuc;
use App\Support\Scopes\TenantScope;
use App\Support\SystemContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\GoogleBusinessProfileServiceProvider;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\LocationsSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\PerformanceSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\ReviewsSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;

require_once __DIR__.'/gbp_bootstrap.php';

// The gbp tables are pre-migrated into the restored test DB by scripts/test-in-app.sh
// (committed, before pest) — the plugin's tables left the core schema dump on extraction.

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileCronTest.php.
 *
 * The three GBP sync crons — port inngest.ts googleBusinessProfileFunctions:
 *   - LocationsSyncJob    (inngest.ts:11-40, every 6h): active connections -> syncLocations
 *   - ReviewsSyncJob      (inngest.ts:42-78, hourly):   selected_for_sync locations of
 *                                                        active connections -> syncReviews
 *   - PerformanceSyncJob  (inngest.ts:80-134, nightly): same selection -> syncPerformance
 *                                                        over a UTC now-30d..now window
 *
 * Each extends PluginScheduledJob, so handle() binds system tenant context and the
 * model queries auto-scope to the run tenant. Per-item errors are swallowed (report)
 * so one bad connection/location never aborts the batch. All Google HTTP is Http::fake()d.
 *
 * Deltas vs the in-tree original:
 *   1. namespace GoogleBusinessProfile → VbGoogleBusinessProfile.
 *   2. the scheduledTasks() registration proof builds the provider from the mounted src
 *      (GBP_SRC/manifest.json) rather than base_path('plugins/google-business-profile').
 *   3. the in-tree "tenant-scoped" test (which only proved the Eloquent tenant scope on
 *      the owner connection) is REPLACED by the #18 proof: the job is run on the live
 *      app_user FORCE-RLS connection with TWO tenants' active connections, and the
 *      run-tenant's rows are the ONLY ones touched — the other tenant's are invisible to
 *      the job under Postgres row-level security (not merely the Eloquent scope).
 *
 * The behaviour tests seed directly into the pre-existing gbp tables and run on the
 * owner (superuser) connection; no install/boot is required (jobs are instantiated
 * directly and the plugin classes load via the PSR-4 autoloader in gbp_bootstrap.php).
 */
const GBP_CRON_SECOND_TENANT = '22222222-2222-2222-2222-222222222222';

/**
 * Seed an active connection backed by a core OAuthConnection grant with a valid
 * (non-expired) stored token, so no refresh round-trip happens (see
 * gbpMakeConnection in gbp_bootstrap.php).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpCronConnection(array $overrides = []): Connection
{
    return gbpMakeConnection(pluginTestUser()->id, $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gbpCronLocation(Connection $connection, array $overrides = []): Location
{
    return Location::withoutTenantScope()->create(array_merge([
        'tenant_type' => $connection->tenant_type,
        'tenant_id' => $connection->tenant_id,
        'connection_id' => $connection->id,
        'google_location_resource_name' => 'locations/loc-1',
        'google_location_id' => 'loc-1',
        'title' => 'Rooftop A',
        'selected_for_sync' => true,
    ], $overrides));
}

/** Fake the locations-list endpoint returning one location. */
function gbpFakeLocations(): void
{
    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [[
                'name' => 'accounts/acc-1/locations/loc-1',
                'title' => 'Rooftop A',
            ]],
        ]),
    ]);
}

/** Fake the reviews-list endpoint returning one review. */
function gbpFakeReviews(): void
{
    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response([
            'reviews' => [[
                'name' => 'accounts/acc-1/locations/loc-1/reviews/rev-1',
                'reviewId' => 'rev-1',
                'comment' => 'Great service',
            ]],
        ]),
    ]);
}

/** Fake the performance endpoints (daily metrics + keyword impressions). */
function gbpFakePerformance(): void
{
    Http::fake([
        'businessprofileperformance.googleapis.com/*fetchMultiDailyMetricsTimeSeries*' => Http::response([
            'multiDailyMetricTimeSeries' => [[
                'dailyMetric' => 'WEBSITE_CLICKS',
                'timeSeries' => ['datedValues' => [
                    ['date' => ['year' => 2026, 'month' => 1, 'day' => 1], 'value' => '10'],
                ]],
            ]],
        ]),
        'businessprofileperformance.googleapis.com/*searchkeywords*' => Http::response([
            'searchKeywordsCounts' => [],
        ]),
    ]);
}

// ── LocationsSyncJob (inngest.ts:11-40) ──────────────────────────────────────

it('LocationsSyncJob syncs every active connection and writes a success run', function () {
    $connection = gbpCronConnection();
    gbpFakeLocations();

    (new LocationsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $run = SyncRun::withoutTenantScope()->where('sync_type', 'locations')->firstOrFail();
    expect($run->status)->toBe('success')
        ->and($run->connection_id)->toBe($connection->id);

    // The location was upserted from the faked payload.
    expect(Location::withoutTenantScope()->where('google_location_id', 'loc-1')->count())->toBe(1);

    $connection->refresh();
    expect($connection->last_locations_synced_at)->not->toBeNull();
});

it('LocationsSyncJob skips a disconnected connection', function () {
    gbpCronConnection(['status' => 'disconnected']);
    gbpFakeLocations();

    (new LocationsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    Http::assertNothingSent();
    expect(SyncRun::withoutTenantScope()->count())->toBe(0);
});

it('LocationsSyncJob swallows a per-connection error and continues the batch', function () {
    // Two active connections; the FIRST location list 500s (client rethrows),
    // the SECOND succeeds. The run must not throw and the second must sync.
    $bad = gbpCronConnection(['google_account_id' => 'acc-bad', 'google_account_resource_name' => 'accounts/acc-bad']);
    $good = gbpCronConnection(['google_account_id' => 'acc-good', 'google_account_resource_name' => 'accounts/acc-good']);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*accounts/acc-bad/*' => Http::response(
            ['error' => ['message' => 'Backend error']], 500, ['Retry-After' => '0'],
        ),
        'mybusinessbusinessinformation.googleapis.com/*accounts/acc-good/*' => Http::response([
            'locations' => [['name' => 'accounts/acc-good/locations/loc-g', 'title' => 'Good Rooftop']],
        ]),
    ]);

    // Must not throw despite the bad connection.
    (new LocationsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    // The good connection still synced (batch continued).
    expect(Location::withoutTenantScope()->where('google_location_id', 'loc-g')->count())->toBe(1)
        ->and(SyncRun::withoutTenantScope()->where('connection_id', $good->id)->where('status', 'success')->count())->toBe(1)
        ->and(SyncRun::withoutTenantScope()->where('connection_id', $bad->id)->where('status', 'failed')->count())->toBe(1);
});

// ── #18 proof: per-tenant isolation under app_user FORCE RLS ──────────────────

it('LocationsSyncJob under app_user FORCE RLS touches only the run-tenant rows (#18)', function () {
    // A committed, unwrapped owner (superuser) connection for the plugin RLS + seed —
    // mirrors GbpRlsIsolationTest. DatabaseTransactions wraps only the DEFAULT (pgsql)
    // connection, so rows/policy written there are invisible to the SEPARATE app_user
    // session; the committed clone makes them visible and holds no DDL lock.
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');

    $tenantA = (string) Str::uuid();
    $tenantB = (string) Str::uuid();
    $priorDefault = config('database.default');

    // Seed a committed core OAuthConnection grant (valid stored token, no refresh
    // round-trip) + a gbp connection referencing it, both on pgsql_ddl so the
    // separate app_user session sees them. The secrets jsonb mirrors the
    // EncryptedJsonKeys storage format (named keys ciphertexted at rest).
    $seedConnection = function (string $tid) {
        $oauthId = (string) Str::uuid();
        DB::connection('pgsql_ddl')->table('oauth_connections')->insert([
            'id' => $oauthId,
            'tenant_type' => 'rooftop',
            'tenant_id' => $tid,
            'provider' => 'google',
            'client_id' => 'cid',
            'secrets' => json_encode([
                'client_secret' => Crypt::encryptString('csecret'),
                'access_token' => Crypt::encryptString('ya29.stored'),
                'refresh_token' => Crypt::encryptString('1//stored'),
            ]),
            'token_expires_at' => now()->addHour(),
            'scopes' => '["https://www.googleapis.com/auth/business.manage"]',
            'status' => 'connected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $id = (string) Str::uuid();
        DB::connection('pgsql_ddl')->table('google_business_profile_connections')->insert([
            'id' => $id,
            'tenant_type' => 'rooftop',
            'tenant_id' => $tid,
            'oauth_connection_id' => $oauthId,
            'google_account_resource_name' => 'accounts/acc-'.substr($tid, 0, 8),
            'google_account_id' => 'acc-'.substr($tid, 0, 8),
            'google_account_name' => 'Acct',
            'granted_scopes_json' => '[]',
            'status' => 'active',
            'connected_by' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    };

    try {
        // Apply the plugin's fail-closed RLS (policy + FORCE) + app_user grant to the
        // (pre-existing) gbp tables on the committed clone. gbpRunMigrations() is
        // idempotent: hasTable guards the CREATE, applyRls() runs unconditionally.
        config(['database.default' => 'pgsql_ddl']);
        DB::purge('pgsql_ddl');
        gbpRunMigrations();

        $connA = $seedConnection($tenantA);
        $connB = $seedConnection($tenantB);

        // Anti-false-pass: both connections are genuinely committed and unsynced, so the
        // isolation assertion below cannot pass just because tenant B's row is missing.
        $before = DB::connection('pgsql_ddl')->table('google_business_profile_connections')
            ->whereIn('tenant_id', [$tenantA, $tenantB])->pluck('last_locations_synced_at', 'id');
        expect($before)->toHaveCount(2)
            ->and($before[$connA])->toBeNull()
            ->and($before[$connB])->toBeNull();

        gbpFakeLocations();

        // Run the six-hourly job for TENANT A on the real runtime posture: non-superuser
        // app_user + fail-closed FORCE RLS. PluginScheduledJob sets the run-tenant GUC, so
        // every read/write happens after the GUC is set → RLS scopes them to tenant A.
        config(['database.default' => 'pgsql_app']);
        DB::purge('pgsql_app');
        TenantGuc::clear();

        (new LocationsSyncJob('rooftop', $tenantA))->handle();

        // RLS is load-bearing (not just the Eloquent scope): under the run-tenant GUC a
        // withoutGlobalScope read on app_user still sees ONLY tenant A — tenant B is
        // invisible to the job at the database layer, so it cannot have been touched.
        $visibleToJob = SystemContext::runAsTenant('rooftop', $tenantA, fn () => Connection::on('pgsql_app')
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('tenant_id', [$tenantA, $tenantB])
            ->pluck('tenant_id')->all());
        expect($visibleToJob)->toBe([$tenantA]);

        // Ground truth on the owner connection (bypasses RLS): tenant A synced, tenant B
        // untouched — no connection stamp, no sync_run, no location.
        $connections = DB::connection('pgsql_ddl')->table('google_business_profile_connections')
            ->whereIn('tenant_id', [$tenantA, $tenantB])->pluck('last_locations_synced_at', 'tenant_id');
        expect($connections[$tenantA])->not->toBeNull()   // A ran
            ->and($connections[$tenantB])->toBeNull();      // B untouched (load-bearing)

        expect(DB::connection('pgsql_ddl')->table('google_business_profile_sync_runs')
            ->where('tenant_id', $tenantA)->count())->toBe(1)
            ->and(DB::connection('pgsql_ddl')->table('google_business_profile_sync_runs')
                ->where('tenant_id', $tenantB)->count())->toBe(0);

        expect(DB::connection('pgsql_ddl')->table('google_business_profile_locations')
            ->where('tenant_id', $tenantA)->count())->toBe(1)
            ->and(DB::connection('pgsql_ddl')->table('google_business_profile_locations')
                ->where('tenant_id', $tenantB)->count())->toBe(0);
    } finally {
        TenantGuc::clear();
        // The gbp tables are shared (pre-existing committed) — delete only the seeded
        // rows rather than dropping the tables. FORCE RLS / the app_user grant stay
        // applied (idempotent; the owner/superuser bypasses FORCE, so other tests are
        // unaffected).
        foreach (['google_business_profile_sync_runs', 'google_business_profile_locations', 'google_business_profile_connections', 'oauth_connections', 'integration_runs'] as $t) {
            DB::connection('pgsql_ddl')->table($t)->whereIn('tenant_id', [$tenantA, $tenantB])->delete();
        }
        config(['database.default' => $priorDefault]);
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});

// ── ReviewsSyncJob (inngest.ts:42-78) ────────────────────────────────────────

it('ReviewsSyncJob syncs only selected_for_sync locations of active connections', function () {
    $connection = gbpCronConnection();
    $selected = gbpCronLocation($connection, ['google_location_id' => 'loc-1', 'google_location_resource_name' => 'locations/loc-1']);
    // Not selected → must be skipped.
    $unselected = gbpCronLocation($connection, ['selected_for_sync' => false, 'google_location_id' => 'loc-2', 'google_location_resource_name' => 'locations/loc-2']);

    gbpFakeReviews();

    (new ReviewsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    // Exactly one reviews run — for the selected location.
    $runs = SyncRun::withoutTenantScope()->where('sync_type', 'reviews')->get();
    expect($runs)->toHaveCount(1)
        ->and($runs->first()->location_id)->toBe($selected->id)
        ->and($runs->first()->status)->toBe('success');

    // The review was upserted for the selected location.
    expect(Review::withoutTenantScope()->where('google_review_id', 'rev-1')->count())->toBe(1);

    // No run for the unselected location.
    expect(SyncRun::withoutTenantScope()->where('location_id', $unselected->id)->count())->toBe(0);
});

it('ReviewsSyncJob skips a selected location whose connection is not active', function () {
    $connection = gbpCronConnection(['status' => 'disconnected']);
    gbpCronLocation($connection);

    Http::fake();

    (new ReviewsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    Http::assertNothingSent();
    expect(SyncRun::withoutTenantScope()->count())->toBe(0);
});

it('ReviewsSyncJob swallows a per-location error and continues the batch', function () {
    $connection = gbpCronConnection();
    $bad = gbpCronLocation($connection, ['google_location_id' => 'loc-bad', 'google_location_resource_name' => 'locations/loc-bad']);
    $good = gbpCronLocation($connection, ['google_location_id' => 'loc-good', 'google_location_resource_name' => 'locations/loc-good']);

    Http::fake([
        'mybusiness.googleapis.com/*/locations/loc-bad/*' => Http::response(
            ['error' => ['message' => 'boom']], 500, ['Retry-After' => '0'],
        ),
        'mybusiness.googleapis.com/*/locations/loc-good/*' => Http::response([
            'reviews' => [['name' => '.../reviews/rev-good', 'reviewId' => 'rev-good']],
        ]),
    ]);

    (new ReviewsSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    // The good location synced; the bad one recorded a failed run.
    expect(Review::withoutTenantScope()->where('google_review_id', 'rev-good')->count())->toBe(1)
        ->and(SyncRun::withoutTenantScope()->where('location_id', $good->id)->where('status', 'success')->count())->toBe(1)
        ->and(SyncRun::withoutTenantScope()->where('location_id', $bad->id)->where('status', 'failed')->count())->toBe(1);
});

// ── PerformanceSyncJob (inngest.ts:80-134) ───────────────────────────────────

it('PerformanceSyncJob syncs selected locations over a UTC now-30d..now window', function () {
    $connection = gbpCronConnection();
    $selected = gbpCronLocation($connection);
    $unselected = gbpCronLocation($connection, ['selected_for_sync' => false, 'google_location_id' => 'loc-2', 'google_location_resource_name' => 'locations/loc-2']);

    gbpFakePerformance();

    (new PerformanceSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $runs = SyncRun::withoutTenantScope()->where('sync_type', 'performance')->get();
    expect($runs)->toHaveCount(1)
        ->and($runs->first()->location_id)->toBe($selected->id)
        ->and($runs->first()->status)->toBe('success');

    expect(SyncRun::withoutTenantScope()->where('location_id', $unselected->id)->count())->toBe(0);

    // The daily-metric row landed for the selected location.
    $connection->refresh();
    expect($connection->last_reporting_synced_at)->not->toBeNull();
});

it('PerformanceSyncJob passes a 30-day-wide UTC window derived from now', function () {
    $connection = gbpCronConnection();
    gbpCronLocation($connection);

    Http::fake([
        'businessprofileperformance.googleapis.com/*' => Http::response([
            'multiDailyMetricTimeSeries' => [],
            'searchKeywordsCounts' => [],
        ]),
    ]);

    (new PerformanceSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    // Assert the fetch carried startDate = now-30d and endDate = now (UTC Y/M/D).
    $end = Carbon::now('UTC');
    $start = $end->copy()->subDays(30);

    Http::assertSent(function ($request) use ($start, $end) {
        $url = $request->url();
        if (! str_contains($url, 'fetchMultiDailyMetricsTimeSeries')) {
            return false;
        }

        return str_contains($url, 'dailyRange.startDate.year='.$start->year)
            && str_contains($url, 'dailyRange.startDate.month='.$start->month)
            && str_contains($url, 'dailyRange.startDate.day='.$start->day)
            && str_contains($url, 'dailyRange.endDate.year='.$end->year)
            && str_contains($url, 'dailyRange.endDate.month='.$end->month)
            && str_contains($url, 'dailyRange.endDate.day='.$end->day);
    });
});

it('PerformanceSyncJob swallows a per-location error and continues the batch', function () {
    $connection = gbpCronConnection();
    $bad = gbpCronLocation($connection, ['google_location_id' => 'loc-bad', 'google_location_resource_name' => 'locations/loc-bad']);
    $good = gbpCronLocation($connection, ['google_location_id' => 'loc-good', 'google_location_resource_name' => 'locations/loc-good']);

    Http::fake([
        'businessprofileperformance.googleapis.com/*locations/loc-bad*' => Http::response(
            ['error' => ['message' => 'boom']], 500, ['Retry-After' => '0'],
        ),
        'businessprofileperformance.googleapis.com/*locations/loc-good*' => Http::response([
            'multiDailyMetricTimeSeries' => [],
            'searchKeywordsCounts' => [],
        ]),
    ]);

    (new PerformanceSyncJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect(SyncRun::withoutTenantScope()->where('location_id', $good->id)->where('status', 'success')->count())->toBe(1)
        ->and(SyncRun::withoutTenantScope()->where('location_id', $bad->id)->where('status', 'failed')->count())->toBe(1);
});

// ── scheduledTasks() registration ────────────────────────────────────────────

it('registers the three GBP crons in scheduledTasks()', function () {
    $dir = gbpSrc();
    $manifest = PluginManifest::fromArray(
        json_decode((string) file_get_contents($dir.'/manifest.json'), true),
    );
    $provider = new GoogleBusinessProfileServiceProvider($manifest, $dir);

    $tasks = collect($provider->scheduledTasks())->keyBy('key');

    expect($tasks['gbp-locations-sync'])->toMatchArray([
        'key' => 'gbp-locations-sync', 'cron' => '0 */6 * * *', 'perTenant' => true, 'job' => LocationsSyncJob::class,
    ]);
    expect($tasks['gbp-reviews-sync'])->toMatchArray([
        'key' => 'gbp-reviews-sync', 'cron' => '0 * * * *', 'perTenant' => true, 'job' => ReviewsSyncJob::class,
    ]);
    expect($tasks['gbp-performance-sync'])->toMatchArray([
        'key' => 'gbp-performance-sync', 'cron' => '30 2 * * *', 'perTenant' => true, 'job' => PerformanceSyncJob::class,
    ]);
});
