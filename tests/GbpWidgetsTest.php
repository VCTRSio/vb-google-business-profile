<?php

declare(strict_types=1);

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileWidgetsTest.php
 * — the 4 dashboard widgets (widgets.ts):
 *   connectedLocations (locations with a non-null connection_id, gated on
 *   gbp.locations.read.rooftop), unrepliedReviews (null reply_comment),
 *   reviewSentiment (last-90d reviews grouped by star_rating with sentiment
 *   colours), recentReviews (5 newest by review_created_at). The last three are
 *   gated on gbp.reviews.read.rooftop.
 *
 * Deltas vs the in-tree original:
 *   1. namespace GoogleBusinessProfile → VbGoogleBusinessProfile.
 *   2. The core test built the provider via `base_path('plugins/google-business-profile')`.
 *      vb-google-business-profile is an EXTERNAL uploaded plugin — it is NOT in
 *      base_path('plugins'); its manifest + src live at the read-only GBP_SRC mount.
 *      The provider is built directly from the mounted source (mirrors HriznWidgetsTest).
 *
 * The resolver closures read through the tenant-scoped models, so we bind a
 * TenantContext for the seeded tenant and seed rows with withoutTenantScope(). The
 * 6 gbp tables already exist in the restored schema, so no install/migrate is needed.
 */

use App\Plugins\PluginManifest;
use App\Support\TenantContext;
use Vctrs\Plugins\VbGoogleBusinessProfile\GoogleBusinessProfileServiceProvider;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

require_once __DIR__.'/gbp_bootstrap.php';

const GBPW_TENANT = PLUGIN_TEST_TENANT;

beforeEach(function () {
    app()->instance(TenantContext::class, new TenantContext(
        '00000000-0000-0000-0000-000000000001', 'rooftop', GBPW_TENANT, 'trace'
    ));
});

function gbpwConnection(array $attrs = []): Connection
{
    static $seq = 0;
    $seq++;

    return Connection::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => GBPW_TENANT,
        'google_account_resource_name' => 'accounts/acc-'.$seq,
        'google_account_id' => 'acc-'.$seq,
        'granted_scopes_json' => [],
        'access_token_encrypted' => 'x',
        'refresh_token_encrypted' => 'y',
        'status' => 'active',
        'connected_by' => '00000000-0000-0000-0000-000000000001',
    ], $attrs));
}

/**
 * Seed a location. connection_id is NOT NULL in the schema, so an omitted
 * connection auto-creates one in the location's tenant (a location always has a
 * connection — core's isNotNull(connectionId) guard is defensive; here every row
 * counts).
 *
 * @param  array<string, mixed>  $attrs
 */
function gbpwLocation(array $attrs = []): Location
{
    static $seq = 0;
    $seq++;

    if (! array_key_exists('connection_id', $attrs)) {
        $tenantId = $attrs['tenant_id'] ?? GBPW_TENANT;
        $attrs['connection_id'] = gbpwConnection(['tenant_id' => $tenantId])->id;
    }

    return Location::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => GBPW_TENANT,
        'google_location_resource_name' => 'locations/loc-'.$seq,
        'google_location_id' => 'loc-'.$seq,
        'title' => 'Rooftop '.$seq,
        'selected_for_sync' => true,
    ], $attrs));
}

/**
 * Seed a review. location_id is NOT NULL in the schema, so an omitted location
 * auto-creates one in the review's tenant.
 *
 * @param  array<string, mixed>  $attrs
 */
function gbpwReview(array $attrs = []): Review
{
    static $seq = 0;
    $seq++;

    if (! array_key_exists('location_id', $attrs)) {
        $tenantId = $attrs['tenant_id'] ?? GBPW_TENANT;
        $attrs['location_id'] = gbpwLocation(['tenant_id' => $tenantId])->id;
    }

    return Review::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => GBPW_TENANT,
        'google_review_resource_name' => 'reviews/rev-'.$seq,
        'google_review_id' => 'rev-'.$seq,
        'star_rating' => 5,
        'review_created_at' => now(),
        'raw_json' => [],
    ], $attrs));
}

function gbpwProvider(): GoogleBusinessProfileServiceProvider
{
    $dir = gbpSrc();
    $manifest = PluginManifest::fromArray(
        json_decode((string) file_get_contents($dir.'/manifest.json'), true),
    );

    return new GoogleBusinessProfileServiceProvider($manifest, $dir);
}

// ── connectedLocations ───────────────────────────────────────────────────────

it('connectedLocations counts locations with a non-null connection_id, gated on locations.read', function () {
    $connection = gbpwConnection();
    gbpwLocation(['connection_id' => $connection->id]);
    gbpwLocation(['connection_id' => $connection->id]);
    // Another tenant — excluded by the tenant scope.
    gbpwLocation(['tenant_id' => '22222222-2222-2222-2222-222222222222']);

    $widgets = gbpwProvider()->widgets();
    expect($widgets)->toHaveKey('connectedLocations');

    [$permission, $resolver] = $widgets['connectedLocations'];
    expect($permission)->toBe('gbp.locations.read.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')
        ->and($result['payload'])->toHaveKeys(['label', 'value'])
        ->and($result['payload']['value'])->toBe(2);
});

// ── unrepliedReviews ─────────────────────────────────────────────────────────

it('unrepliedReviews counts reviews with a null reply_comment, gated on reviews.read', function () {
    $location = gbpwLocation();
    // Two unreplied + one replied.
    gbpwReview(['location_id' => $location->id, 'reply_comment' => null]);
    gbpwReview(['location_id' => $location->id, 'reply_comment' => null]);
    gbpwReview(['location_id' => $location->id, 'reply_comment' => 'Thanks!']);
    // Another tenant — excluded.
    gbpwReview(['tenant_id' => '22222222-2222-2222-2222-222222222222', 'reply_comment' => null]);

    [$permission, $resolver] = gbpwProvider()->widgets()['unrepliedReviews'];
    expect($permission)->toBe('gbp.reviews.read.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')
        ->and($result['payload']['value'])->toBe(2);
});

// ── reviewSentiment ──────────────────────────────────────────────────────────

it('reviewSentiment builds 5 sentiment-coloured slices from last-90d reviews', function () {
    $location = gbpwLocation();

    // 1★ (red), 2★ (red), 3★ (orange), 5★ ×2 (green) — all inside 90d.
    gbpwReview(['location_id' => $location->id, 'star_rating' => 1, 'review_created_at' => now()->subDays(5)]);
    gbpwReview(['location_id' => $location->id, 'star_rating' => 2, 'review_created_at' => now()->subDays(5)]);
    gbpwReview(['location_id' => $location->id, 'star_rating' => 3, 'review_created_at' => now()->subDays(5)]);
    gbpwReview(['location_id' => $location->id, 'star_rating' => 5, 'review_created_at' => now()->subDays(5)]);
    gbpwReview(['location_id' => $location->id, 'star_rating' => 5, 'review_created_at' => now()->subDays(5)]);
    // Outside the 90-day window — must be excluded.
    gbpwReview(['location_id' => $location->id, 'star_rating' => 5, 'review_created_at' => now()->subDays(120)]);

    [$permission, $resolver] = gbpwProvider()->widgets()['reviewSentiment'];
    expect($permission)->toBe('gbp.reviews.read.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('chart')
        ->and($result['payload'])->toHaveKeys(['label', 'data']);

    $data = $result['payload']['data'];
    // Always five slices (1★..5★), zero-filled, in order.
    expect($data)->toHaveCount(5)
        ->and($data[0])->toMatchArray(['label' => '1★', 'value' => 1, 'color' => '#ef4444'])
        ->and($data[1])->toMatchArray(['label' => '2★', 'value' => 1, 'color' => '#ef4444'])
        ->and($data[2])->toMatchArray(['label' => '3★', 'value' => 1, 'color' => '#f97316'])
        ->and($data[3])->toMatchArray(['label' => '4★', 'value' => 0, 'color' => '#22c55e'])
        ->and($data[4])->toMatchArray(['label' => '5★', 'value' => 2, 'color' => '#22c55e']);
});

// ── recentReviews ────────────────────────────────────────────────────────────

it('recentReviews lists the 5 newest reviews by review_created_at with core row shape', function () {
    $location = gbpwLocation();

    // Six reviews; only the 5 newest should appear (oldest excluded).
    for ($i = 0; $i < 6; $i++) {
        gbpwReview([
            'location_id' => $location->id,
            'reviewer_display_name' => 'Reviewer '.$i,
            'star_rating' => 4,
            'review_created_at' => now()->subDays(10 - $i), // i=5 is newest
        ]);
    }

    // A review with no reviewer name → label falls back to 'Anonymous'. Newest of all.
    gbpwReview([
        'location_id' => $location->id,
        'reviewer_display_name' => null,
        'star_rating' => 3,
        'review_created_at' => now(),
    ]);

    [$permission, $resolver] = gbpwProvider()->widgets()['recentReviews'];
    expect($permission)->toBe('gbp.reviews.read.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('list')
        ->and($result['payload'])->toHaveKeys(['label', 'items'])
        ->and($result['payload']['items'])->toHaveCount(5);

    // The newest row is the anonymous 3-star review.
    $first = $result['payload']['items'][0];
    expect($first['label'])->toBe('Anonymous')
        ->and($first['sublabel'])->toBe('3 stars')
        ->and($first['value'])->toBeString();
});
