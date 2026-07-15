<?php

declare(strict_types=1);

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileTest.php.
 *
 * The original core test exercised a server-rendered Inertia surface
 * (GET /dashboard/google-business-profile → GoogleBusinessProfile/Index) plus an
 * in-tree PluginManager discovery (`new PluginManager(base_path('plugins'))`) and a
 * web POST /dashboard/google-business-profile/connect. None apply to the EXTRACTED
 * plugin: vb-google-business-profile is an uploaded plugin (not in base_path('plugins')),
 * and its React UI left the core Vite build — the Inertia pages are retired. The
 * behaviour those pages covered is now proven elsewhere:
 *   - overview aggregates (was …/Index) → the enveloped `/api/v1/gbp/*` reads (GbpReadTest);
 *   - the OAuth-config-error connect flow (was POST …/connect) → GbpConnectTest
 *     (POST /api/v1/gbp/connect → 422 error envelope);
 *   - the location sync-selection toggle → GbpMutationTest.
 *
 * This file keeps the manifest→nav discovery proof (built from the mounted src) and
 * the two core dashboard widget HTTP endpoints (/api/v1/widgets/*). The plugin is
 * installed + booted in beforeEach so its provider (widgets) and routes are live.
 */

use App\Plugins\PluginManifest;
use Vctrs\Plugins\VbGoogleBusinessProfile\GoogleBusinessProfileServiceProvider;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

require_once __DIR__.'/gbp_bootstrap.php';

beforeEach(function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/** Build the plugin provider from the read-only mounted source (GBP_SRC). */
function gbpTestProvider(): GoogleBusinessProfileServiceProvider
{
    $dir = gbpSrc();
    $manifest = PluginManifest::fromArray(json_decode((string) file_get_contents($dir.'/manifest.json'), true));

    return new GoogleBusinessProfileServiceProvider($manifest, $dir);
}

function gbpTestConnection(string $userId): Connection
{
    return Connection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/test-gbp',
        'google_account_id' => 'test-gbp',
        'google_account_name' => 'Test Account',
        'granted_scopes_json' => [],
        'access_token_encrypted' => 'x',
        'refresh_token_encrypted' => 'y',
        'status' => 'active',
        'connected_by' => $userId,
    ]);
}

function gbpTestLocation(Connection $connection): Location
{
    return Location::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $connection->id,
        'google_location_resource_name' => 'locations/test-1',
        'google_location_id' => 'test-1',
        'title' => 'Test Rooftop',
        'selected_for_sync' => false,
        'profile_json' => [],
    ]);
}

it('discovers the google-business-profile plugin manifest, nav item and core widgets', function () {
    // Task 8 dropped the gbp.averageRating stub for core's four widgets; the manifest +
    // provider registry now expose the core keys (e.g. connectedLocations).
    $provider = gbpTestProvider();

    expect($provider->manifest())->not->toBeNull()
        ->and(array_column($provider->navItems(), 'key'))->toContain('google-business-profile')
        ->and(array_keys($provider->widgets()))->toContain('connectedLocations');
});

// core widgets.ts: connectedLocations/unrepliedReviews/reviewSentiment/recentReviews.
// The stub gbp.averageRating widget was dropped (Task 8) in favour of core's four.
it('resolves core widgets connectedLocations + reviewSentiment over the HTTP dispatcher with real payloads', function () {
    $u = pluginTestUser();
    $connection = gbpTestConnection($u->id);
    $location = gbpTestLocation($connection);

    // Two 5★ + one 1★ review inside the 90-day window; one replied.
    foreach ([5, 5, 1] as $i => $rating) {
        Review::withoutTenantScope()->create([
            'tenant_type' => 'rooftop',
            'tenant_id' => PLUGIN_TEST_TENANT,
            'location_id' => $location->id,
            'google_review_resource_name' => 'reviews/w-'.$i,
            'google_review_id' => 'w-'.$i,
            'reviewer_display_name' => 'R'.$i,
            'star_rating' => $rating,
            'review_created_at' => now()->subDay(),
            'reply_comment' => $i === 0 ? 'thanks' : null,
            'raw_json' => [],
        ]);
    }

    // connectedLocations = locations with a non-null connection_id (1).
    $this->actingAs($u)->getJson('/api/v1/widgets/connectedLocations')
        ->assertOk()
        ->assertJsonPath('data.type', 'metric')
        ->assertJsonPath('data.payload.value', 1);

    // reviewSentiment = 5 sentiment-coloured slices, 1★=red/3★=orange/5★=green.
    $sentiment = $this->actingAs($u)->getJson('/api/v1/widgets/reviewSentiment')
        ->assertOk()
        ->assertJsonPath('data.type', 'chart')
        ->json('data.payload.data');

    expect($sentiment)->toHaveCount(5)
        ->and($sentiment[0])->toMatchArray(['label' => '1★', 'value' => 1, 'color' => '#ef4444'])
        ->and($sentiment[2])->toMatchArray(['label' => '3★', 'value' => 0, 'color' => '#f97316'])
        ->and($sentiment[4])->toMatchArray(['label' => '5★', 'value' => 2, 'color' => '#22c55e']);
});

it('denies the connectedLocations widget without a gbp permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/widgets/connectedLocations')->assertForbidden();
});
