<?php

declare(strict_types=1);

use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunStatus;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

require_once __DIR__.'/gbp_bootstrap.php';

beforeEach(function () {
    gbpRunMigrations();
    $this->user = pluginTestUser();
    gbpBindTenant($this->user->id);
});

it('records a succeeded gbp_locations_sync IntegrationRun with cadence', function () {
    // gbpMakeConnection() = the fixture GbpSyncTest already uses to create an
    // active Connection with a valid (non-expired) access token. Reuse it verbatim.
    $connection = gbpMakeConnection($this->user->id);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(['locations' => []]),
    ]);

    app(GbpSyncService::class)->syncLocations($connection, $this->user->id);

    $run = IntegrationRun::withoutTenantScope()
        ->where('integration_type', 'gbp_locations_sync')
        ->where('target_ref', $connection->id)
        ->firstOrFail();

    expect($run->status)->toBe(IntegrationRunStatus::Succeeded)
        ->and($run->triggered_by)->toBe($this->user->id)
        ->and($run->expected_next_at)->not->toBeNull()
        ->and($run->stats)->toHaveKey('locationsSynced')
        ->and(json_encode($run->stats))->not->toContain('token');
    // cadence 21600s ≈ 6h in the future
    expect($run->expected_next_at->timestamp)->toBeGreaterThan(now()->addHours(5)->timestamp);
});

it('records a failed gbp_locations_sync IntegrationRun (cadence still armed) when the Google call errors', function () {
    $connection = gbpMakeConnection($this->user->id);

    Http::fake([
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response('boom', 500),
    ]);

    try {
        app(GbpSyncService::class)->syncLocations($connection, $this->user->id);
    } catch (\Throwable) {
        // syncLocations re-throws after recording the failed run.
    }

    $run = IntegrationRun::withoutTenantScope()
        ->where('integration_type', 'gbp_locations_sync')
        ->where('target_ref', $connection->id)
        ->firstOrFail();

    expect($run->status)->toBe(IntegrationRunStatus::Failed)
        ->and($run->expected_next_at)->not->toBeNull();
});
