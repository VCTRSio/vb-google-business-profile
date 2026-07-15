<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

/**
 * Hourly reviews sync — ports googleBusinessProfileReviewsSyncFn
 * (inngest.ts:42-78, cron `0 * * * *`). Loads every selected_for_sync location
 * whose owning connection is ACTIVE (inner-join in core) and refreshes its
 * reviews via GbpSyncService::syncReviews.
 *
 * Extends PluginScheduledJob so handle() re-establishes system tenant context:
 * the Location query is auto-scoped to the run tenant (BelongsToTenant). A
 * non-selected location is skipped, and per-location errors are swallowed with
 * report($e) so one bad location never aborts the batch (inngest per-step catch).
 */
class ReviewsSyncJob extends PluginScheduledJob
{
    protected function run(): void
    {
        /** @var list<Location> $locations */
        $locations = Location::query()
            ->where('selected_for_sync', true)
            ->whereHas('connection', fn ($q) => $q->where('status', 'active'))
            ->get()
            ->all();

        $sync = app(GbpSyncService::class);

        foreach ($locations as $location) {
            try {
                $sync->syncReviews($location->id, $location->tenant_type, $location->tenant_id);
            } catch (\Throwable $e) {
                // One bad location must not abort the run (inngest per-step catch).
                report($e);
            }
        }
    }
}
