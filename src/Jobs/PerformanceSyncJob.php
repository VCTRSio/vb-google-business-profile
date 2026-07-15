<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use Illuminate\Support\Carbon;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

/**
 * Nightly performance sync — ports googleBusinessProfilePerformanceSyncFn
 * (inngest.ts:80-134, cron `30 2 * * *`). Loads every selected_for_sync location
 * whose owning connection is ACTIVE and refreshes its performance metrics via
 * GbpSyncService::syncPerformance over a UTC now()-30d .. now() window computed
 * once per run (inngest.ts:105-118).
 *
 * Extends PluginScheduledJob so handle() re-establishes system tenant context:
 * the Location query is auto-scoped to the run tenant (BelongsToTenant). A
 * non-selected location is skipped, and per-location errors are swallowed with
 * report($e) so one bad location never aborts the batch (inngest per-step catch).
 */
class PerformanceSyncJob extends PluginScheduledJob
{
    /** Trailing window fetched each run (inngest.ts:105-107). */
    private const WINDOW_DAYS = 30;

    protected function run(): void
    {
        /** @var list<Location> $locations */
        $locations = Location::query()
            ->where('selected_for_sync', true)
            ->whereHas('connection', fn ($q) => $q->where('status', 'active'))
            ->get()
            ->all();

        // UTC now()-30d .. now() {year,month,day} window (inngest.ts:105-118).
        $end = Carbon::now('UTC');
        $start = $end->copy()->subDays(self::WINDOW_DAYS);

        $startDate = ['year' => $start->year, 'month' => $start->month, 'day' => $start->day];
        $endDate = ['year' => $end->year, 'month' => $end->month, 'day' => $end->day];

        $sync = app(GbpSyncService::class);

        foreach ($locations as $location) {
            try {
                $sync->syncPerformance(
                    $location->id,
                    $location->tenant_type,
                    $location->tenant_id,
                    $startDate,
                    $endDate,
                );
            } catch (\Throwable $e) {
                // One bad location must not abort the run (inngest per-step catch).
                report($e);
            }
        }
    }
}
