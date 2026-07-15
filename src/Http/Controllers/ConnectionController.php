<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

/**
 * Session-authed /api/v1/gbp/connections + /api/v1/gbp/sync-runs endpoints.
 * Ports core router.ts getConnectionStatus (active connections), getSyncRuns
 * (recent sync history), syncLocations (rooftop locations sync) and disconnect
 * (soft-delete a connection). Each route is gated on its core permission by the
 * route middleware; every query is auto-scoped to the acting tenant via
 * BelongsToTenant.
 */
class ConnectionController extends Controller
{
    /**
     * GET /api/v1/gbp/connections
     *
     * List active connections for the current tenant, newest-first. Mirrors core
     * getConnectionStatus (router.ts:90).
     */
    public function status(): JsonResponse
    {
        $connections = Connection::query()
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Connection $c): array => [
                'id' => $c->id,
                'googleAccountId' => $c->google_account_id,
                'googleAccountName' => $c->google_account_name,
                'status' => $c->status,
                'lastLocationsSyncedAt' => $c->last_locations_synced_at,
                'lastReviewsSyncedAt' => $c->last_reviews_synced_at,
                'lastReportingSyncedAt' => $c->last_reporting_synced_at,
                'createdAt' => $c->created_at,
                'updatedAt' => $c->updated_at,
            ])
            ->all();

        return ApiResponse::success(['connections' => $connections]);
    }

    /**
     * GET /api/v1/gbp/sync-runs?limit
     *
     * Recent sync run history for the tenant, newest-first. Mirrors core
     * getSyncRuns (router.ts:340): limit 1..100, default 10.
     */
    public function syncRuns(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        $runs = SyncRun::query()
            ->orderByDesc('created_at')
            ->limit((int) ($validated['limit'] ?? 10))
            ->get();

        return ApiResponse::success(['runs' => $runs]);
    }

    /**
     * POST /api/v1/gbp/connections/{connectionId}/sync-locations
     *
     * Trigger a locations sync for one active connection. Mirrors core
     * syncLocations (router.ts:363): the connection must be active AND belong to
     * the acting tenant (404 otherwise — the BelongsToTenant scope + the explicit
     * active filter), then delegate to GbpSyncService::syncLocations with the
     * caller as actor. Gated gbp.locations.sync.rooftop by the route middleware.
     */
    public function syncLocations(GbpSyncService $sync, string $connectionId): JsonResponse
    {
        /** @var Connection $connection */
        $connection = Connection::query()
            ->where('status', 'active')
            ->findOrFail($connectionId);

        $result = $sync->syncLocations($connection, app(TenantContext::class)->userId());

        return ApiResponse::success(['locationsSynced' => $result['locationsSynced']]);
    }

    /**
     * POST /api/v1/gbp/connections/{connectionId}/disconnect
     *
     * Soft-delete a connection by flipping its status to `disconnected`. Mirrors
     * core disconnect (router.ts:772): findOrFail under the tenant scope (404
     * otherwise) then write the status. Gated gbp.settings.write.rooftop.
     *
     * FLAG: like core (router.ts:796), this leaves the connection's locations,
     * reviews and performance rows in place — they are orphaned, not cascaded.
     * 1:1 with core behaviour (no cleanup on disconnect).
     */
    public function disconnect(string $connectionId): JsonResponse
    {
        /** @var Connection $connection */
        $connection = Connection::query()->findOrFail($connectionId);

        $connection->forceFill([
            'status' => 'disconnected',
            'updated_at' => now(),
        ])->save();

        return ApiResponse::success(['disconnected' => true]);
    }
}
