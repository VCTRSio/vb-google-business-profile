<?php

declare(strict_types=1);

use App\Plugins\PluginSettings;
use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;

require_once __DIR__.'/gbp_bootstrap.php';

// The gbp tables are pre-migrated into the restored test DB by scripts/test-in-app.sh
// (committed, before pest) — no per-test migration hook needed here.

/**
 * Task 2: every location upsert materializes a location → rooftop 'mirrors' edge in
 * the host entity_references table (via App\Support\EntityReferenceService), so any
 * sibling can discover a rooftop's GBP locations without importing gbp models. The
 * link is best-effort and idempotent (core link() has a unique 7-tuple index).
 * These are pure service tests running on the owner (superuser) connection; all
 * Google HTTP is Http::fake()'d.
 */
function gbpLinkConnection(): Connection
{
    return Connection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/acc-1', 'google_account_id' => 'acc-1',
        'granted_scopes_json' => [],
        'access_token_encrypted' => Crypt::encryptString('t'),
        'refresh_token_encrypted' => Crypt::encryptString('r'),
        'access_token_expires_at' => now()->addHour(), 'status' => 'active',
        'connected_by' => pluginTestUser()->id,
    ]);
}
function gbpLinkFake(): void
{
    app()->instance(PluginSettings::class, new class extends PluginSettings
    {
        public function resolve(string $slug): array
        {
            return [];
        }
    });
    Http::fake(['mybusinessbusinessinformation.googleapis.com/*' => Http::response([
        'locations' => [['name' => 'accounts/acc-1/locations/loc-1', 'title' => 'Rooftop A']],
    ])]);
}

it('links a newly-synced location to its rooftop with a mirrors edge', function () {
    $conn = gbpLinkConnection();
    gbpLinkFake();

    app(GbpSyncService::class)->syncLocations($conn);

    $loc = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    $edges = app(EntityReferenceService::class)->forSource('rooftop', PLUGIN_TEST_TENANT, GbpRelation::LOCATION_SOURCE_TYPE, $loc->id);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('rooftop')
        ->and($edges[0]['target_id'])->toBe(PLUGIN_TEST_TENANT)
        ->and($edges[0]['relation'])->toBe(GbpRelation::MIRRORS);

    // Discoverable from the rooftop side.
    $fromTarget = app(EntityReferenceService::class)->forTarget('rooftop', PLUGIN_TEST_TENANT, 'rooftop', PLUGIN_TEST_TENANT);
    expect(collect($fromTarget)->pluck('source_id'))->toContain($loc->id);
});

it('does not duplicate the mirrors edge on re-sync (idempotent)', function () {
    $conn = gbpLinkConnection();
    gbpLinkFake();

    app(GbpSyncService::class)->syncLocations($conn);
    app(GbpSyncService::class)->syncLocations($conn);

    $loc = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    expect(app(EntityReferenceService::class)->forSource('rooftop', PLUGIN_TEST_TENANT, GbpRelation::LOCATION_SOURCE_TYPE, $loc->id))->toHaveCount(1);
});
