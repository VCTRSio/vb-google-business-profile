<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile;

use App\Support\Scopes\TenantScope;
use Illuminate\Support\Carbon;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

/**
 * Sanctioned cross-plugin read seam for gbp — the first thing gbp exposes to siblings.
 * Array-returning, explicitly tenant-scoped, PII-free (no reviewer name/photo, no OAuth
 * tokens). Mirrors the OemCertDirectory / InventoryDirectory conventions.
 */
class GbpDirectory
{
    /**
     * @return array{connectedLocations: int, unrepliedReviews: int, averageRating90d: float|null}
     */
    public function reputationSummary(string $tenantType, string $tenantId): array
    {
        $base = fn () => Review::query()->withoutGlobalScope(TenantScope::class)
            ->where('tenant_type', $tenantType)->where('tenant_id', $tenantId);

        $connected = Location::query()->withoutGlobalScope(TenantScope::class)
            ->where('tenant_type', $tenantType)->where('tenant_id', $tenantId)
            ->whereNotNull('connection_id')->count();

        $unreplied = $base()->whereNull('reply_comment')->count();

        $avg = $base()->where('star_rating', '>=', 1)
            ->where('review_created_at', '>=', Carbon::now('UTC')->subDays(90))
            ->avg('star_rating');

        return [
            'connectedLocations' => $connected,
            'unrepliedReviews' => $unreplied,
            'averageRating90d' => $avg !== null ? round((float) $avg, 2) : null,
        ];
    }

    /**
     * PII-free list of the tenant's mirrored locations.
     *
     * @return list<array{id: string, title: string, primaryCategory: string|null, googleLocationId: string}>
     */
    public function locationsFor(string $tenantType, string $tenantId): array
    {
        return Location::query()->withoutGlobalScope(TenantScope::class)
            ->where('tenant_type', $tenantType)->where('tenant_id', $tenantId)
            ->orderBy('title')
            ->get()
            ->map(fn (Location $l): array => [
                'id' => (string) $l->id,
                'title' => (string) $l->title,
                'primaryCategory' => $l->primary_category,
                'googleLocationId' => (string) $l->google_location_id,
            ])
            ->all();
    }
}
