<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

/**
 * Session-authed /api/v1/gbp/locations endpoints. Ports core router.ts
 * listLocations (163), setLocationSyncSelection (400) and syncPerformance (491):
 * list locations for the tenant, toggle a location's selected_for_sync flag, and
 * trigger a performance sync for a location window. Each route is gated on its
 * core permission by the route middleware; every query is auto-scoped to the
 * acting tenant via BelongsToTenant.
 */
class LocationController extends Controller
{
    /**
     * GET /api/v1/gbp/locations?connectionId
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'connectionId' => 'sometimes|uuid',
        ]);

        $locations = Location::query()
            ->when(
                isset($validated['connectionId']),
                fn ($q) => $q->where('connection_id', $validated['connectionId']),
            )
            ->orderBy('title')
            ->get()
            ->map(fn (Location $l): array => [
                'id' => $l->id,
                'title' => $l->title,
                'googleLocationId' => $l->google_location_id,
                'primaryCategory' => $l->primary_category,
                'phoneNumber' => $l->phone_number,
                'websiteUrl' => $l->website_url,
                'openInfoStatus' => $l->open_info_status,
                'selectedForSync' => $l->selected_for_sync,
                'lastSyncedAt' => $l->last_synced_at,
            ])
            ->all();

        return ApiResponse::success(['locations' => $locations]);
    }

    /**
     * POST /api/v1/gbp/locations/{locationId}/selection {selectedForSync}
     *
     * Toggle a location's selected_for_sync flag. Mirrors core
     * setLocationSyncSelection (router.ts:400): findOrFail under the tenant scope
     * (404 otherwise), then persist the flag. Replaces the old dashboard PUT
     * /locations/{id} sync-toggle. Gated gbp.locations.sync.rooftop.
     */
    public function setLocationSyncSelection(Request $request, string $locationId): JsonResponse
    {
        $validated = $request->validate([
            'selectedForSync' => ['required', 'boolean'],
        ]);

        /** @var Location $location */
        $location = Location::query()->findOrFail($locationId);

        $location->forceFill([
            'selected_for_sync' => $validated['selectedForSync'],
            'updated_at' => now(),
        ])->save();

        return ApiResponse::success(['updated' => true]);
    }

    /**
     * POST /api/v1/gbp/locations/{locationId}/sync-performance {startDate,endDate}
     *
     * Trigger a performance sync for a location window. Mirrors core
     * syncPerformance (router.ts:491): findOrFail the location under the tenant
     * scope (404 otherwise), validate the {year,month,day} date bounds, then
     * delegate to GbpSyncService::syncPerformance with the caller as actor. Gated
     * gbp.locations.sync.rooftop.
     */
    public function syncPerformance(Request $request, GbpSyncService $sync, string $locationId): JsonResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'array'],
            'startDate.year' => ['required', 'integer'],
            'startDate.month' => ['required', 'integer'],
            'startDate.day' => ['required', 'integer'],
            'endDate' => ['required', 'array'],
            'endDate.year' => ['required', 'integer'],
            'endDate.month' => ['required', 'integer'],
            'endDate.day' => ['required', 'integer'],
        ]);

        /** @var Location $location */
        $location = Location::query()->findOrFail($locationId);

        $result = $sync->syncPerformance(
            $location->id,
            $location->tenant_type,
            $location->tenant_id,
            $validated['startDate'],
            $validated['endDate'],
            app(TenantContext::class)->userId(),
        );

        return ApiResponse::success(['metricRowsSynced' => $result['metricRowsSynced']]);
    }
}
