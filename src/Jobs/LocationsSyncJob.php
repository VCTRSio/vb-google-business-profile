<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

/**
 * Six-hourly locations sync — ports googleBusinessProfileLocationsSyncFn
 * (inngest.ts:11-40, cron "0 [slash]6 * * *", every 6 hours). Loads every ACTIVE
 * connection in the run tenant and refreshes its locations via
 * GbpSyncService::syncLocations.
 *
 * Extends PluginScheduledJob so handle() re-establishes system tenant context:
 * the Connection query is auto-scoped to the run tenant (BelongsToTenant), so no
 * other tenant's connections are ever touched. Per-connection errors are swallowed
 * with report($e) so one bad connection never aborts the batch (mirrors inngest's
 * per-step isolation).
 */
class LocationsSyncJob extends PluginScheduledJob
{
    protected function run(): void
    {
        /** @var list<Connection> $connections */
        $connections = Connection::query()
            ->where('status', 'active')
            ->get()
            ->all();

        $sync = app(GbpSyncService::class);

        foreach ($connections as $connection) {
            try {
                $sync->syncLocations($connection);
            } catch (\Throwable $e) {
                // One bad connection must not abort the run (inngest per-step catch).
                report($e);
            }
        }
    }
}
