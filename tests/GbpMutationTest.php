<?php

declare(strict_types=1);

use App\Plugins\PluginSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Session-authed /api/v1/gbp/* MUTATION endpoints — extracted-plugin port of core
 * tests/Feature/Plugins/GoogleBusinessProfileMutationTest.php.
 *
 * Ports core router.ts syncLocations (363) / setLocationSyncSelection (400) /
 * syncReviews (451) / syncPerformance (491) / disconnect (772). Each is gated on
 * its core permission by the route middleware, findOrFails the target under the
 * BelongsToTenant scope (404 cross-tenant), and delegates to GbpSyncService (with
 * TenantContext::userId() as the actor) or performs the toggle/status write.
 *
 * Two things differ from the in-tree core test (identical to GbpReadTest):
 *   1. The plugin is NOT in the app tree, so beforeEach installs + boots the
 *      signed artifact (gbpInstallSignedAndBoot) to make its routes live.
 *   2. Every mutation returns the canonical App\Support\ApiResponse envelope, so
 *      each happy path additionally asserts `->assertJson(['status' => 'success'])`;
 *      the `data.*` payload shape is byte-for-byte the core shape. The tenant-scoped
 *      not-found (a stale/hostile id under another tenant → 404) and validation
 *      (422) failure paths render as raw Laravel responses, 1:1 with core — asserted
 *      by status code only, never an enveloped error body.
 *
 * Auth is a SESSION (actingAs → the `web` guard the session-api group resolves
 * through) — never a Bearer token. Every networked path is Http::fake()'d.
 */
beforeEach(function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/**
 * Seed an active connection with Crypt-encrypted tokens (never near expiry, so the
 * sync methods use the stored token without a refresh round-trip).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpMutConnection(string $userId, array $overrides = []): Connection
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
        'connected_by' => $userId,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gbpMutLocation(Connection $connection, array $overrides = []): Location
{
    return Location::withoutTenantScope()->create(array_merge([
        'tenant_type' => $connection->tenant_type,
        'tenant_id' => $connection->tenant_id,
        'connection_id' => $connection->id,
        'google_location_resource_name' => 'locations/loc-1',
        'google_location_id' => 'loc-1',
        'title' => 'Rooftop A',
        'selected_for_sync' => true,
        'profile_json' => [],
    ], $overrides));
}

/**
 * Bind a PluginSettings stub so syncLocations' autoSyncNewLocations resolve() does
 * not require the manifest admin field or a TenantContext binding.
 */
function gbpMutFakeSettings(): void
{
    app()->instance(PluginSettings::class, new class extends PluginSettings
    {
        public function resolve(string $slug): array
        {
            return [];
        }
    });
}

// ── syncLocations (can:gbp.locations.sync.rooftop) ───────────────────────────

it('runs syncLocations for an active connection under the sync permission', function () {
    $u = pluginTestUser();
    $connection = gbpMutConnection($u->id);
    gbpMutFakeSettings();

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response([
            'locations' => [['name' => 'accounts/acc-1/locations/loc-9', 'title' => 'Rooftop Z']],
        ]),
    ]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$connection->id.'/sync-locations')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.locationsSynced', 1);

    expect(Location::withoutTenantScope()->where('google_location_id', 'loc-9')->count())->toBe(1);
});

it('404s syncLocations when the connection is not active', function () {
    $u = pluginTestUser();
    $connection = gbpMutConnection($u->id, ['status' => 'disconnected']);

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$connection->id.'/sync-locations')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('404s syncLocations for a connection belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpMutConnection($u->id, ['tenant_id' => (string) Str::uuid()]);

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$other->id.'/sync-locations')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('denies syncLocations without the locations.sync permission', function () {
    $u = pluginTestUser('employee'); // has gbp.reviews.read but no locations.sync
    $connection = gbpMutConnection($u->id);

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$connection->id.'/sync-locations')
        ->assertForbidden();
});

// ── setLocationSyncSelection (can:gbp.locations.sync.rooftop) ─────────────────

it('toggles selected_for_sync via setLocationSyncSelection', function () {
    $u = pluginTestUser();
    $location = gbpMutLocation(gbpMutConnection($u->id), ['selected_for_sync' => false]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/selection', ['selectedForSync' => true])
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.updated', true);

    expect($location->fresh()->selected_for_sync)->toBeTrue();
});

it('404s setLocationSyncSelection for a location belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpMutConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $location = gbpMutLocation($other);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/selection', ['selectedForSync' => true])
        ->assertNotFound();
});

it('422s setLocationSyncSelection when selectedForSync is missing', function () {
    $u = pluginTestUser();
    $location = gbpMutLocation(gbpMutConnection($u->id));

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/selection', [])
        ->assertUnprocessable();
});

it('denies setLocationSyncSelection without the locations.sync permission', function () {
    $u = pluginTestUser('employee');
    $location = gbpMutLocation(gbpMutConnection($u->id));

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/selection', ['selectedForSync' => false])
        ->assertForbidden();
});

// ── syncReviews (can:gbp.reviews.reply.rooftop) ──────────────────────────────

it('runs syncReviews for a location under the reviews.reply permission', function () {
    $u = pluginTestUser();
    $location = gbpMutLocation(gbpMutConnection($u->id));

    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response([
            'reviews' => [['name' => 'accounts/acc-1/locations/loc-1/reviews/rev-1', 'reviewId' => 'rev-1']],
        ]),
    ]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-reviews')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.reviewsSynced', 1);
});

it('404s syncReviews for a location belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpMutConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $location = gbpMutLocation($other);

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-reviews')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('denies syncReviews without the reviews.reply permission', function () {
    $u = pluginTestUser('employee'); // has gbp.reviews.read but no reviews.reply
    $location = gbpMutLocation(gbpMutConnection($u->id));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-reviews')
        ->assertForbidden();
});

// ── syncPerformance (can:gbp.locations.sync.rooftop) ─────────────────────────

it('runs syncPerformance for a location under the sync permission', function () {
    $u = pluginTestUser();
    $location = gbpMutLocation(gbpMutConnection($u->id));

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

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-performance', [
            'startDate' => ['year' => 2026, 'month' => 1, 'day' => 1],
            'endDate' => ['year' => 2026, 'month' => 1, 'day' => 31],
        ])
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.metricRowsSynced', 1);

    expect(PerformanceMetric::withoutTenantScope()->where('location_id', $location->id)->count())->toBe(1);
});

it('404s syncPerformance for a location belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpMutConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $location = gbpMutLocation($other);

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-performance', [
            'startDate' => ['year' => 2026, 'month' => 1, 'day' => 1],
            'endDate' => ['year' => 2026, 'month' => 1, 'day' => 31],
        ])
        ->assertNotFound();

    Http::assertNothingSent();
});

it('422s syncPerformance when the date window is missing', function () {
    $u = pluginTestUser();
    $location = gbpMutLocation(gbpMutConnection($u->id));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-performance', [])
        ->assertUnprocessable();

    Http::assertNothingSent();
});

it('denies syncPerformance without the locations.sync permission', function () {
    $u = pluginTestUser('employee');
    $location = gbpMutLocation(gbpMutConnection($u->id));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/locations/'.$location->id.'/sync-performance', [
            'startDate' => ['year' => 2026, 'month' => 1, 'day' => 1],
            'endDate' => ['year' => 2026, 'month' => 1, 'day' => 31],
        ])
        ->assertForbidden();
});

// ── disconnect (can:gbp.settings.write.rooftop) ──────────────────────────────

it('disconnects a connection and drops it from getConnectionStatus', function () {
    $u = pluginTestUser();
    $connection = gbpMutConnection($u->id);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$connection->id.'/disconnect')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.disconnected', true);

    expect($connection->fresh()->status)->toBe('disconnected');

    // getConnectionStatus only returns active connections → the disconnected one is gone.
    $this->actingAs($u)->getJson('/api/v1/gbp/connections')
        ->assertOk()
        ->assertJsonCount(0, 'data.connections');
});

it('404s disconnect for a connection belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpMutConnection($u->id, ['tenant_id' => (string) Str::uuid()]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$other->id.'/disconnect')
        ->assertNotFound();
});

it('denies disconnect without the settings.write permission', function () {
    $u = pluginTestUser('employee'); // has gbp.reviews.read but no settings.write
    $connection = gbpMutConnection($u->id);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/connections/'.$connection->id.'/disconnect')
        ->assertForbidden();
});
