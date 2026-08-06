<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;

require_once __DIR__.'/gbp_bootstrap.php';

// The gbp tables are pre-migrated into the restored test DB by scripts/test-in-app.sh
// (committed, before pest) — the plugin's tables left the core schema dump on extraction.

function gbpEvConnection(): Connection
{
    return Connection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/acc-1', 'google_account_id' => 'acc-1',
        'granted_scopes_json' => [],
        'access_token_encrypted' => Crypt::encryptString('t'),
        'refresh_token_encrypted' => Crypt::encryptString('r'),
        'access_token_expires_at' => now()->addHour(), 'status' => 'active',
        'connected_by' => pluginTestUser()->id,
    ]);
}
function gbpEvLocation(Connection $c): Location
{
    return Location::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $c->id, 'google_location_resource_name' => 'locations/loc-1',
        'google_location_id' => 'loc-1', 'title' => 'Rooftop A', 'selected_for_sync' => true,
    ]);
}
function gbpEvFakeReviews(array $reviews): void
{
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['reviews' => $reviews])]);
}

// A caller-supplied user actor id. Must be a real uuid: syncReviews stamps the
// actor onto sync_runs.triggered_by, which is a uuid column (the brief's 'user-9'
// placeholder would 22P02 there, independent of the event wiring under test).
const GBP_EV_ACTOR = '99999999-9999-9999-9999-999999999999';

it('fires a low-star task + a feed event when a new 1-2 star review arrives', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpEvFakeReviews([['name' => '.../reviews/r1', 'reviewId' => 'r1', 'starRating' => 'ONE', 'comment' => 'Bad', 'reviewer' => ['displayName' => 'Jo']]]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT, GBP_EV_ACTOR);

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->priority === 'high'
        && str_contains($e->title, '1★') && $e->requestedBy === GBP_EV_ACTOR
        && $e->pluginNamespace === 'vb-google-business-profile');
    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'gbp.review.low_star'
        && $e->sourceType === 'vb-google-business-profile.review');
});

it('fires only a feed event (no task) for a new 4-5 star review', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpEvFakeReviews([['name' => '.../reviews/r2', 'reviewId' => 'r2', 'starRating' => 'FIVE']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'gbp.review.received');
    Event::assertNotDispatched(TaskRequested::class);
});

it('uses the system actor when no actor id is supplied (cron path)', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpEvFakeReviews([['name' => '.../reviews/r3', 'reviewId' => 'r3', 'starRating' => 'TWO']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->requestedBy === TenantContext::SYSTEM_ACTOR);
});

it('does not re-fire events when an already-seen review is re-synced (idempotent)', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [['name' => '.../reviews/r4', 'reviewId' => 'r4', 'starRating' => 'ONE']]])
        ->push(['reviews' => [['name' => '.../reviews/r4', 'reviewId' => 'r4', 'starRating' => 'ONE']]])]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);
    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    Event::assertDispatchedTimes(FeedEventRequested::class, 1);
});

it('inserts one row and fires events once when the same review is synced twice (atomic dedup)', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [['name' => '.../reviews/dup', 'reviewId' => 'dup', 'starRating' => 'ONE', 'comment' => 'Bad']]])
        ->push(['reviews' => [['name' => '.../reviews/dup', 'reviewId' => 'dup', 'starRating' => 'ONE', 'comment' => 'Bad']]])]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);
    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    // Exactly one persisted review row for the (tenant, google_review_id) pair …
    expect(\Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review::withoutTenantScope()
        ->where('tenant_id', PLUGIN_TEST_TENANT)->where('google_review_id', 'dup')->count())->toBe(1);
    // … and its reputation events fired exactly once.
    Event::assertDispatchedTimes(FeedEventRequested::class, 1);
    Event::assertDispatchedTimes(TaskRequested::class, 1);
});

it('stores the mapped star_rating from the Google enum', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpEvFakeReviews([['name' => '.../reviews/r5', 'reviewId' => 'r5', 'starRating' => 'FOUR']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    expect(Location::find($loc->id)?->reviews()->where('google_review_id', 'r5')->first()?->star_rating)->toBe(4);
});
