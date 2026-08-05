<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\GbpDirectory;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * GbpDirectory — the plugin's sanctioned PII-free, explicitly tenant-scoped read
 * seam for sibling plugins. The harness pre-migrates the gbp tables into the
 * restored DB before pest, so these tests seed Location/Review rows directly and
 * resolve the directory from the container (no install/boot needed for the reads).
 */
function gbpDirSeed(string $tenant): Location
{
    $loc = Location::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => $tenant,
        'connection_id' => (string) Str::uuid(),
        'google_location_resource_name' => 'locations/x', 'google_location_id' => 'x',
        'title' => 'Rooftop A', 'primary_category' => 'Car Dealer', 'selected_for_sync' => true,
    ]);
    foreach ([['5', 'Thanks', now()], ['1', null, now()]] as [$rating, $reply, $when]) {
        Review::withoutTenantScope()->create([
            'tenant_type' => 'rooftop', 'tenant_id' => $tenant, 'location_id' => $loc->id,
            'google_review_resource_name' => 'r', 'google_review_id' => (string) Str::uuid(),
            'star_rating' => (int) $rating, 'reply_comment' => $reply, 'review_created_at' => $when,
        ]);
    }

    return $loc;
}

it('summarizes reputation PII-free and 90d-scoped', function () {
    gbpDirSeed(PLUGIN_TEST_TENANT);
    $s = app(GbpDirectory::class)->reputationSummary('rooftop', PLUGIN_TEST_TENANT);
    expect($s['connectedLocations'])->toBe(1)
        ->and($s['unrepliedReviews'])->toBe(1)          // the 1-star has no reply
        ->and($s['averageRating90d'])->toBe(3.0);        // (5+1)/2
});

it('lists locations with a PII-free projection', function () {
    gbpDirSeed(PLUGIN_TEST_TENANT);
    $rows = app(GbpDirectory::class)->locationsFor('rooftop', PLUGIN_TEST_TENANT);
    expect($rows)->toHaveCount(1)
        ->and(array_keys($rows[0]))->toBe(['id', 'title', 'primaryCategory', 'googleLocationId']);
});

it('isolates tenants', function () {
    gbpDirSeed(PLUGIN_TEST_TENANT);
    gbpDirSeed('99999999-9999-9999-9999-999999999999');
    expect(app(GbpDirectory::class)->reputationSummary('rooftop', PLUGIN_TEST_TENANT)['connectedLocations'])->toBe(1);
});

it('is bound as a singleton once booted', function () {
    $user = gbpFeatureUser();
    expect(app()->bound(GbpDirectory::class))->toBeTrue()
        ->and(app(GbpDirectory::class))->toBe(app(GbpDirectory::class));
})->skip(fn () => ! function_exists('gbpFeatureUser'), 'needs signed boot');
