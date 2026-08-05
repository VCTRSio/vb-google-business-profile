<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

require_once __DIR__.'/gbp_bootstrap.php';

// The gbp tables left the core schema dump when the plugin was extracted, so this
// pure-service suite must create them directly (idempotent — mirrors GbpMigrationsTest
// / GbpRlsIsolationTest). Prior to this the suite silently relied on tables-in-dump.
beforeEach(fn () => gbpRunMigrations());

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileSyncTest.php
 * — GbpSyncService::syncLocations / syncReviews / syncPerformance.
 *
 * Only the namespace changed (GoogleBusinessProfile → VbGoogleBusinessProfile);
 * behaviour is byte-for-byte the in-tree original. These are pure service tests: the
 * plugin classes load via the PSR-4 autoloader in gbp_bootstrap.php, the 6 gbp tables
 * already exist in the restored schema, and the container autowires GbpSyncService (its
 * only deps are the two concrete Google clients). No install/boot is needed. All Google
 * HTTP is Http::fake()'d; every DB read/write runs on the owner (superuser) connection.
 *
 * Ports service.ts syncGoogleBusinessProfileLocations (223) / …Reviews (354) /
 * …Performance (535): each opens a sync_run, does the work, and closes the run
 * success/failed. Reviews/performance tenant-scope the initial location SELECT
 * (service.ts:357-360 security note). Performance hard-deletes then reinserts the
 * location's rows (service.ts:613). autoSyncNewLocations is resolved via
 * PluginSettings and honored as the default for a NEW location's selected_for_sync.
 */

/**
 * Seed an active connection with Crypt-encrypted tokens (never near expiry, so the
 * sync methods use the stored token without a refresh round-trip).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpSyncConnection(array $overrides = []): Connection
{
    return Connection::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/acc-1',
        'google_account_id' => 'acc-1',
        'google_account_name' => 'Test Account',
        'granted_scopes_json' => [],
        'access_token_encrypted' => Crypt::encryptString('stored-access-token'),
        'refresh_token_encrypted' => Crypt::encryptString('stored-refresh-token'),
        'access_token_expires_at' => now()->addHour(),
        'status' => 'active',
        'connected_by' => pluginTestUser()->id,
    ], $overrides));
}

/**
 * Seed a location owned by $connection (defaults to PLUGIN_TEST_TENANT).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpSyncLocation(Connection $connection, array $overrides = []): Location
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

/**
 * Bind a PluginSettings stub whose resolve() returns a fixed payload — lets the
 * suite pin the resolved autoSyncNewLocations value without a manifest admin field
 * and without a TenantContext binding.
 *
 * @param  array<string, mixed>  $resolved
 */
function gbpFakeSettings(array $resolved): void
{
    app()->instance(PluginSettings::class, new class($resolved) extends PluginSettings
    {
        /** @param array<string, mixed> $resolved */
        public function __construct(private readonly array $resolved) {}

        public function resolve(string $slug): array
        {
            return $this->resolved;
        }
    });
}

// ── syncLocations ────────────────────────────────────────────────────────────

it('inserts locations defaulting selected_for_sync to the resolved autoSyncNewLocations (true), stamps the connection, and writes a success run', function () {
    $connection = gbpSyncConnection();
    // No manifest setting present → resolve() has no key → `?? true`.
    gbpFakeSettings([]);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [[
                'name' => 'accounts/acc-1/locations/loc-1',
                'title' => 'Rooftop A',
                'storeCode' => 'STORE-1',
                'phoneNumbers' => ['primaryPhone' => '+1-555-0100'],
                'websiteUri' => 'https://rooftop-a.example',
                'primaryCategory' => ['displayName' => 'Car Dealer'],
                'openInfo' => ['status' => 'OPEN'],
            ]],
        ]),
    ]);

    $result = app(GbpSyncService::class)->syncLocations($connection);

    expect($result['locationsSynced'])->toBe(1);

    $location = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    expect($location->title)->toBe('Rooftop A')
        ->and($location->store_code)->toBe('STORE-1')
        ->and($location->phone_number)->toBe('+1-555-0100')
        ->and($location->website_url)->toBe('https://rooftop-a.example')
        ->and($location->primary_category)->toBe('Car Dealer')
        ->and($location->open_info_status)->toBe('OPEN')
        ->and($location->selected_for_sync)->toBeTrue()
        ->and($location->google_location_resource_name)->toBe('accounts/acc-1/locations/loc-1')
        ->and($location->last_synced_at)->not->toBeNull()
        ->and($location->profile_json['title'])->toBe('Rooftop A');

    $connection->refresh();
    expect($connection->last_locations_synced_at)->not->toBeNull();

    $run = SyncRun::withoutTenantScope()->where('id', $result['runId'])->firstOrFail();
    expect($run->sync_type)->toBe('locations')
        ->and($run->status)->toBe('success')
        ->and($run->connection_id)->toBe($connection->id)
        ->and($run->records_fetched)->toBe(1)
        ->and($run->records_upserted)->toBe(1)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        // QOL row f invariant: a SUCCESS run never writes error_details_json — it
        // stays at the `{}` default (array-cast → []); only closeRunFailed fills it.
        ->and($run->error_details_json)->toBe([]);
});

it('defaults a new location selected_for_sync to a resolved autoSyncNewLocations of false', function () {
    $connection = gbpSyncConnection();
    gbpFakeSettings(['autoSyncNewLocations' => false]);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [['name' => 'accounts/acc-1/locations/loc-2', 'title' => 'Rooftop B']],
        ]),
    ]);

    app(GbpSyncService::class)->syncLocations($connection);

    $location = Location::withoutTenantScope()->where('google_location_id', 'loc-2')->firstOrFail();
    expect($location->selected_for_sync)->toBeFalse();
});

it('keeps an existing location selected_for_sync value on re-sync (does not clobber with the default)', function () {
    $connection = gbpSyncConnection();
    // Existing row was deselected by a user; autoSync default is true — must NOT flip it back.
    gbpSyncLocation($connection, ['google_location_id' => 'loc-1', 'selected_for_sync' => false]);
    gbpFakeSettings([]); // → autoSyncNewLocations defaults true

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [['name' => 'accounts/acc-1/locations/loc-1', 'title' => 'Rooftop A Renamed']],
        ]),
    ]);

    app(GbpSyncService::class)->syncLocations($connection);

    expect(Location::withoutTenantScope()->where('google_location_id', 'loc-1')->count())->toBe(1);
    $location = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    expect($location->selected_for_sync)->toBeFalse()
        ->and($location->title)->toBe('Rooftop A Renamed');
});

it('writes a failed run and re-throws when the locations fetch errors', function () {
    $connection = gbpSyncConnection();
    gbpFakeSettings([]);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(
            ['error' => ['message' => 'Backend error']],
            500,
            ['Retry-After' => '0'],
        ),
    ]);

    $threw = null;
    try {
        app(GbpSyncService::class)->syncLocations($connection);
    } catch (RuntimeException $e) {
        $threw = $e;
    }

    expect($threw)->not->toBeNull();

    $run = SyncRun::withoutTenantScope()->where('sync_type', 'locations')->latest('created_at')->firstOrFail();
    expect($run->status)->toBe('failed')
        ->and($run->error_summary)->toContain('HTTP 500')
        ->and($run->completed_at)->not->toBeNull();

    // QOL row f: error_details_json is now a populated, bounded, structured array
    // (core leaves it at its `{}` default) — enough to debug a failed run.
    expect($run->error_details_json)->toBeArray()
        ->and($run->error_details_json)->not->toBe([])
        ->and($run->error_details_json['exception'])->toBe('RuntimeException')
        ->and($run->error_details_json['message'])->toBe($run->error_summary)
        ->and($run->error_details_json['sync_type'])->toBe('locations')
        ->and($run->error_details_json['connection_id'])->toBe($connection->id)
        ->and($run->error_details_json['failed_at'])->toBeString()
        // bounded: no full stack trace dumped.
        ->and($run->error_details_json)->not->toHaveKey('trace');

    $connection->refresh();
    expect($connection->last_locations_synced_at)->toBeNull();
});

// ── syncReviews ──────────────────────────────────────────────────────────────

it('upserts reviews, stamps timestamps, and writes a success run', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response([
            'reviews' => [[
                'name' => 'accounts/acc-1/locations/loc-1/reviews/rev-1',
                'reviewId' => 'rev-1',
                'reviewer' => ['displayName' => 'Jane', 'profilePhotoUrl' => 'https://img.example/j.png'],
                'starRating' => 'FIVE',
                'comment' => 'Great service',
                'createTime' => '2026-01-02T03:04:05Z',
                'updateTime' => '2026-01-03T03:04:05Z',
                'reviewReply' => ['comment' => 'Thanks!', 'updateTime' => '2026-01-04T03:04:05Z'],
            ], [
                'name' => 'accounts/acc-1/locations/loc-1/reviews/rev-2',
                'starRating' => 'THREE',
            ]],
        ]),
    ]);

    $result = app(GbpSyncService::class)->syncReviews($location->id, 'rooftop', PLUGIN_TEST_TENANT);

    expect($result['reviewsSynced'])->toBe(2);

    // First review: reviewId present, full field map.
    $r1 = Review::withoutTenantScope()->where('google_review_id', 'rev-1')->firstOrFail();
    expect($r1->reviewer_display_name)->toBe('Jane')
        ->and($r1->reviewer_profile_photo_url)->toBe('https://img.example/j.png')
        ->and($r1->star_rating)->toBe(5) // 'FIVE' enum → mapped 5 (was the (int)-cast 0 bug)
        ->and($r1->comment)->toBe('Great service')
        ->and($r1->reply_comment)->toBe('Thanks!')
        ->and($r1->review_created_at)->not->toBeNull()
        ->and($r1->review_updated_at)->not->toBeNull()
        ->and($r1->reply_updated_at)->not->toBeNull()
        ->and($r1->last_synced_at)->not->toBeNull()
        ->and($r1->google_review_resource_name)->toBe('accounts/acc-1/locations/loc-1/reviews/rev-1');

    // Second review: no reviewId → last path segment of name.
    $r2 = Review::withoutTenantScope()->where('google_review_id', 'rev-2')->firstOrFail();
    expect($r2->star_rating)->toBe(3) // 'THREE' enum → mapped 3
        ->and($r2->reviewer_display_name)->toBeNull();

    $location->refresh();
    $connection->refresh();
    expect($location->last_synced_at)->not->toBeNull()
        ->and($connection->last_reviews_synced_at)->not->toBeNull();

    $run = SyncRun::withoutTenantScope()->where('id', $result['runId'])->firstOrFail();
    expect($run->sync_type)->toBe('reviews')
        ->and($run->status)->toBe('success')
        ->and($run->location_id)->toBe($location->id)
        ->and($run->records_fetched)->toBe(2)
        ->and($run->records_upserted)->toBe(2);
});

it('re-syncing reviews updates the existing row rather than duplicating', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    Http::fake([
        'mybusiness.googleapis.com/*' => Http::sequence()
            ->push(['reviews' => [['name' => '.../reviews/rev-1', 'reviewId' => 'rev-1', 'comment' => 'v1']]])
            ->push(['reviews' => [['name' => '.../reviews/rev-1', 'reviewId' => 'rev-1', 'comment' => 'v2']]]),
    ]);

    app(GbpSyncService::class)->syncReviews($location->id, 'rooftop', PLUGIN_TEST_TENANT);
    app(GbpSyncService::class)->syncReviews($location->id, 'rooftop', PLUGIN_TEST_TENANT);

    expect(Review::withoutTenantScope()->where('google_review_id', 'rev-1')->count())->toBe(1);
    expect(Review::withoutTenantScope()->where('google_review_id', 'rev-1')->firstOrFail()->comment)->toBe('v2');
});

it('does not find a location owned by another tenant (tenant-scoped SELECT)', function () {
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    Http::fake();

    expect(fn () => app(GbpSyncService::class)->syncReviews(
        $location->id,
        'rooftop',
        '22222222-2222-2222-2222-222222222222', // different tenant
    ))->toThrow(RuntimeException::class, 'location not found');

    Http::assertNothingSent();
});

// ── syncPerformance ──────────────────────────────────────────────────────────

/** @return array<string, Closure> */
function gbpPerformanceFakes(): array
{
    return [
        'businessprofileperformance.googleapis.com/*fetchMultiDailyMetricsTimeSeries*' => Http::response([
            'multiDailyMetricTimeSeries' => [[
                'dailyMetric' => 'WEBSITE_CLICKS',
                'timeSeries' => ['datedValues' => [
                    ['date' => ['year' => 2026, 'month' => 1, 'day' => 1], 'value' => '10'],
                    ['date' => ['year' => 2026, 'month' => 1, 'day' => 2], 'value' => '15'],
                ]],
            ]],
        ]),
        'businessprofileperformance.googleapis.com/*searchkeywords*' => Http::response([
            'searchKeywordsCounts' => [[
                'searchKeyword' => 'auto repair',
                'monthlySearchKeywordCounts' => [[
                    'month' => ['year' => 2026, 'month' => 1],
                    'insightsValue' => ['value' => '42'],
                ]],
            ]],
        ]),
    ];
}

it('hard-deletes then reinserts window + keyword rows and writes a success run', function () {
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    // A stale performance row that MUST be hard-deleted by the sync.
    PerformanceMetric::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'location_id' => $location->id,
        'metric_key' => 'STALE_METRIC',
        'bucket_start' => now(),
        'metric_value' => 999.0,
    ]);

    Http::fake(gbpPerformanceFakes());

    $result = app(GbpSyncService::class)->syncPerformance(
        $location->id,
        'rooftop',
        PLUGIN_TEST_TENANT,
        ['year' => 2026, 'month' => 1, 'day' => 1],
        ['year' => 2026, 'month' => 1, 'day' => 31],
    );

    // 2 daily points + 1 keyword month = 3 rows; stale row gone.
    expect($result['metricRowsSynced'])->toBe(3);
    expect(PerformanceMetric::withoutTenantScope()->where('metric_key', 'STALE_METRIC')->count())->toBe(0);

    $daily = PerformanceMetric::withoutTenantScope()
        ->where('location_id', $location->id)->where('metric_key', 'WEBSITE_CLICKS')->get();
    expect($daily)->toHaveCount(2)
        ->and($daily->firstWhere('metric_value', 10.0))->not->toBeNull()
        ->and($daily->firstWhere('metric_value', 15.0))->not->toBeNull();

    $kw = PerformanceMetric::withoutTenantScope()
        ->where('location_id', $location->id)->where('metric_key', 'SEARCH_KEYWORD_IMPRESSIONS')->firstOrFail();
    expect($kw->dimension_key)->toBe('search_keyword')
        ->and($kw->dimension_value)->toBe('auto repair')
        ->and($kw->metric_value)->toBe(42.0)
        ->and($kw->bucket_end)->toBeNull();

    $connection->refresh();
    expect($connection->last_reporting_synced_at)->not->toBeNull();

    $run = SyncRun::withoutTenantScope()->where('id', $result['runId'])->firstOrFail();
    expect($run->sync_type)->toBe('performance')
        ->and($run->status)->toBe('success')
        ->and($run->records_fetched)->toBe(3)
        ->and($run->records_upserted)->toBe(3);
});

it('a second performance sync does not duplicate rows', function () {
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    Http::fake(gbpPerformanceFakes());

    app(GbpSyncService::class)->syncPerformance(
        $location->id, 'rooftop', PLUGIN_TEST_TENANT,
        ['year' => 2026, 'month' => 1, 'day' => 1], ['year' => 2026, 'month' => 1, 'day' => 31],
    );
    app(GbpSyncService::class)->syncPerformance(
        $location->id, 'rooftop', PLUGIN_TEST_TENANT,
        ['year' => 2026, 'month' => 1, 'day' => 1], ['year' => 2026, 'month' => 1, 'day' => 31],
    );

    expect(PerformanceMetric::withoutTenantScope()->where('location_id', $location->id)->count())->toBe(3);
});

it('does not find a performance location owned by another tenant', function () {
    $connection = gbpSyncConnection();
    $location = gbpSyncLocation($connection);

    Http::fake();

    expect(fn () => app(GbpSyncService::class)->syncPerformance(
        $location->id,
        'rooftop',
        '22222222-2222-2222-2222-222222222222',
        ['year' => 2026, 'month' => 1, 'day' => 1],
        ['year' => 2026, 'month' => 1, 'day' => 31],
    ))->toThrow(RuntimeException::class, 'location not found');

    Http::assertNothingSent();
});
