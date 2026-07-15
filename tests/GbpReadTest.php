<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Session-authed /api/v1/gbp/* READ endpoints — extracted-plugin port of core
 * tests/Feature/Plugins/GoogleBusinessProfileReadTest.php.
 *
 * Two things differ from the in-tree core test:
 *   1. The plugin is NOT in the app tree, so beforeEach installs + boots the
 *      signed artifact (gbpInstallSignedAndBoot) to make its routes live — the
 *      same pattern vb-hrizn uses.
 *   2. The reads now run under the `session-api` middleware group and return the
 *      canonical App\Support\ApiResponse envelope, so every OK read additionally
 *      asserts `->assertJson(['status' => 'success'])`. The `data.*` payload
 *      shape is byte-for-byte the core shape (the envelope's `data` key carries
 *      exactly what the raw response carried under `data`).
 *
 * Auth is a SESSION (actingAs → the `web` guard, which the `auth:sanctum` guard
 * in the session-api group resolves through) — never a Bearer token.
 */
beforeEach(function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/**
 * @param  array<string, mixed>  $attrs
 */
function gbpReadConnection(string $userId, array $attrs = []): Connection
{
    return Connection::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/'.Str::uuid(),
        'google_account_id' => (string) Str::uuid(),
        'google_account_name' => 'Test Account',
        'granted_scopes_json' => [],
        'access_token_encrypted' => 'x',
        'refresh_token_encrypted' => 'y',
        'status' => 'active',
        'connected_by' => $userId,
    ], $attrs));
}

/**
 * @param  array<string, mixed>  $attrs
 */
function gbpReadLocation(Connection $connection, array $attrs = []): Location
{
    return Location::withoutTenantScope()->create(array_merge([
        'tenant_type' => $connection->tenant_type,
        'tenant_id' => $connection->tenant_id,
        'connection_id' => $connection->id,
        'google_location_resource_name' => 'locations/'.Str::uuid(),
        'google_location_id' => (string) Str::uuid(),
        'title' => 'Test Rooftop',
        'selected_for_sync' => false,
        'profile_json' => [],
    ], $attrs));
}

/**
 * @param  array<string, mixed>  $attrs
 */
function gbpReadReview(Location $location, array $attrs = []): Review
{
    return Review::withoutTenantScope()->create(array_merge([
        'tenant_type' => $location->tenant_type,
        'tenant_id' => $location->tenant_id,
        'location_id' => $location->id,
        'google_review_resource_name' => 'reviews/'.Str::uuid(),
        'google_review_id' => (string) Str::uuid(),
        'reviewer_display_name' => 'Reviewer',
        'star_rating' => 4,
        'comment' => 'Nice',
        'review_created_at' => now(),
        'raw_json' => [],
    ], $attrs));
}

/**
 * @param  array<string, mixed>  $attrs
 */
function gbpReadMetric(Location $location, array $attrs = []): PerformanceMetric
{
    return PerformanceMetric::withoutTenantScope()->create(array_merge([
        'tenant_type' => $location->tenant_type,
        'tenant_id' => $location->tenant_id,
        'location_id' => $location->id,
        'metric_key' => 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
        'dimension_key' => null,
        'dimension_value' => null,
        'bucket_start' => now()->subDays(2),
        'metric_value' => 10.0,
        'raw_json' => [],
    ], $attrs));
}

/**
 * @param  array<string, mixed>  $attrs
 */
function gbpReadSyncRun(string $tenantId, array $attrs = []): SyncRun
{
    return SyncRun::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => $tenantId,
        'sync_type' => 'locations',
        'status' => 'success',
        'records_fetched' => 1,
        'records_upserted' => 1,
        'error_details_json' => [],
    ], $attrs));
}

// ── getConnectionStatus (can:gbp.settings.read.rooftop) ──────────────────────

it('lists active connections for the tenant (enveloped)', function () {
    $u = pluginTestUser();
    gbpReadConnection($u->id);
    gbpReadConnection($u->id, ['status' => 'disconnected']);

    $this->actingAs($u)->getJson('/api/v1/gbp/connections')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(1, 'data.connections')
        ->assertJsonPath('data.connections.0.status', 'active');
});

it('does not return connections from another tenant', function () {
    $u = pluginTestUser();
    gbpReadConnection($u->id, ['tenant_id' => (string) Str::uuid()]);

    $this->actingAs($u)->getJson('/api/v1/gbp/connections')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(0, 'data.connections');
});

it('denies getConnectionStatus without the settings.read permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/gbp/connections')->assertForbidden();
});

// ── listLocations (can:gbp.locations.read.rooftop) ───────────────────────────

it('lists locations, optionally filtered by connectionId (enveloped)', function () {
    $u = pluginTestUser();
    $c1 = gbpReadConnection($u->id);
    $c2 = gbpReadConnection($u->id);
    gbpReadLocation($c1, ['title' => 'Alpha']);
    gbpReadLocation($c2, ['title' => 'Beta']);

    $this->actingAs($u)->getJson('/api/v1/gbp/locations')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(2, 'data.locations');

    $this->actingAs($u)->getJson('/api/v1/gbp/locations?connectionId='.$c1->id)
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(1, 'data.locations')
        ->assertJsonPath('data.locations.0.title', 'Alpha');
});

it('does not return locations from another tenant', function () {
    $u = pluginTestUser();
    $other = gbpReadConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    gbpReadLocation($other);

    $this->actingAs($u)->getJson('/api/v1/gbp/locations')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(0, 'data.locations');
});

it('denies listLocations without the locations.read permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/gbp/locations')->assertForbidden();
});

// ── listReviews (can:gbp.reviews.read.rooftop) ───────────────────────────────

it('lists reviews newest-first, honouring limit (enveloped)', function () {
    $u = pluginTestUser();
    $loc = gbpReadLocation(gbpReadConnection($u->id));
    gbpReadReview($loc, ['review_created_at' => now()->subDays(3), 'comment' => 'old']);
    gbpReadReview($loc, ['review_created_at' => now()->subDay(), 'comment' => 'new']);

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(2, 'data.reviews')
        ->assertJsonPath('data.reviews.0.comment', 'new');

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews?limit=1')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(1, 'data.reviews');
});

it('filters reviews by locationId and unrepliedOnly (enveloped)', function () {
    $u = pluginTestUser();
    $connection = gbpReadConnection($u->id);
    $locA = gbpReadLocation($connection, ['title' => 'A']);
    $locB = gbpReadLocation($connection, ['title' => 'B']);
    gbpReadReview($locA, ['reply_comment' => 'Thanks!']);
    gbpReadReview($locA, ['reply_comment' => null]);
    gbpReadReview($locB);

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews?locationId='.$locA->id)
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(2, 'data.reviews');

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews?locationId='.$locA->id.'&unrepliedOnly=1')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(1, 'data.reviews')
        ->assertJsonPath('data.reviews.0.replyComment', null);
});

it('does not return reviews from another tenant', function () {
    $u = pluginTestUser();
    $other = gbpReadConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    gbpReadReview(gbpReadLocation($other));

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(0, 'data.reviews');
});

it('denies listReviews without the reviews.read permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/gbp/reviews')->assertForbidden();
});

// ── getReportingOverview (can:gbp.reporting.read.rooftop) ─────────────────────

it('sums metrics and returns top keywords for a location (enveloped)', function () {
    $u = pluginTestUser();
    $loc = gbpReadLocation(gbpReadConnection($u->id));

    // Two non-keyword rows for the same metric → summed in totals.
    gbpReadMetric($loc, ['metric_key' => 'IMPRESSIONS', 'metric_value' => 10.0, 'bucket_start' => now()->subDay()]);
    gbpReadMetric($loc, ['metric_key' => 'IMPRESSIONS', 'metric_value' => 5.0, 'bucket_start' => now()->subDays(2)]);
    gbpReadMetric($loc, ['metric_key' => 'CALLS', 'metric_value' => 3.0, 'bucket_start' => now()->subDay()]);

    // Keyword rows → topKeywords, sorted desc by impressions.
    gbpReadMetric($loc, [
        'metric_key' => 'IMPRESSIONS',
        'dimension_key' => 'search_keyword',
        'dimension_value' => 'oil change',
        'metric_value' => 2.0,
        'bucket_start' => now()->subDay(),
    ]);
    gbpReadMetric($loc, [
        'metric_key' => 'IMPRESSIONS',
        'dimension_key' => 'search_keyword',
        'dimension_value' => 'brake repair',
        'metric_value' => 20.0,
        'bucket_start' => now()->subDay(),
    ]);

    // Stale row outside the window → excluded.
    gbpReadMetric($loc, ['metric_key' => 'IMPRESSIONS', 'metric_value' => 99.0, 'bucket_start' => now()->subDays(60)]);

    $this->actingAs($u)->getJson('/api/v1/gbp/reporting?locationId='.$loc->id.'&days=30')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.totals.IMPRESSIONS', 15)
        ->assertJsonPath('data.totals.CALLS', 3)
        ->assertJsonCount(2, 'data.topKeywords')
        ->assertJsonPath('data.topKeywords.0.keyword', 'brake repair')
        ->assertJsonPath('data.topKeywords.0.impressions', 20)
        ->assertJsonPath('data.topKeywords.1.keyword', 'oil change');
});

it('404s getReportingOverview for a location belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpReadConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $loc = gbpReadLocation($other);

    $this->actingAs($u)->getJson('/api/v1/gbp/reporting?locationId='.$loc->id)
        ->assertNotFound();
});

it('denies getReportingOverview without the reporting.read permission', function () {
    $u = pluginTestUser('billing_manager');
    $loc = gbpReadLocation(gbpReadConnection($u->id));

    $this->actingAs($u)->getJson('/api/v1/gbp/reporting?locationId='.$loc->id)->assertForbidden();
});

// ── getSyncRuns (can:gbp.settings.read.rooftop) ──────────────────────────────

it('lists sync runs newest-first honouring limit (enveloped)', function () {
    $u = pluginTestUser();
    gbpReadSyncRun(PLUGIN_TEST_TENANT, ['created_at' => now()->subDays(2)]);
    gbpReadSyncRun(PLUGIN_TEST_TENANT, ['created_at' => now()->subDay()]);

    $this->actingAs($u)->getJson('/api/v1/gbp/sync-runs')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(2, 'data.runs');

    $this->actingAs($u)->getJson('/api/v1/gbp/sync-runs?limit=1')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(1, 'data.runs');
});

it('does not return sync runs from another tenant', function () {
    $u = pluginTestUser();
    gbpReadSyncRun((string) Str::uuid());

    $this->actingAs($u)->getJson('/api/v1/gbp/sync-runs')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonCount(0, 'data.runs');
});

it('denies getSyncRuns without the settings.read permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/gbp/sync-runs')->assertForbidden();
});
