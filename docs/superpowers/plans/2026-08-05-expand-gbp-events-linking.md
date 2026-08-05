# vb-google-business-profile Expand — Reputation Events + Linking (implementation plan)

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.
> Steps use checkbox (`- [ ]`) syntax. Opus 4.8 for BOTH implementer and reviewer.

**Goal:** Add reputation events (TaskRequested/FeedEventRequested on new reviews), a
PII-free `GbpDirectory` outbound seam, a `location→rooftop 'mirrors'` entity_references
edge, and fix the `star_rating` enum→int parse — all zero-core, in-plugin.

**Architecture:** All writes flow through `GbpSyncService` (cron + manual). New support
classes `GbpRelation` (vocab) + `GbpRating` (enum mapper); new `GbpDirectory` seam; a
light UI badge. No migration, no new route/permission. Ships v1.1.0.

**Tech Stack:** PHP 8 / Laravel (plugin runtime), Pest (`bash scripts/test-in-app.sh`),
React ESM UI + vitest.

## Global Constraints
- **Firewall:** ZERO edits under `/home/carmelo/Work/VCTRS/vctrbase-php`. After every
  task, `git -C ../../vctrbase-php status --porcelain` MUST be empty. Plugin
  files/tests/docs are firewall-exempt.
- Consume host seams by class import + `app(...)`; never import sibling plugin Eloquent
  models. Verified signatures are in the design spec (`docs/superpowers/specs/2026-08-05-expand-gbp-events-linking-design.md`).
- Zero-core relation vocab: redeclare relation/source/target strings plugin-locally
  (core `EntityReferenceService::link()` does not validate them).
- Events are **best-effort** (`try/catch (\Throwable) { report($e); }`) and never abort
  a sync. Fired **only on the new-insert branch** (`$existing === null`) → idempotent.
- All reads/writes tenant-scoped: `withoutGlobalScope(TenantScope::class)` + explicit
  `where('tenant_type'/'tenant_id')` (the plugin's established idiom).
- `dist/` is rebuilt for the UI task but **NOT committed** (only `ui/` sources).
- **Harness note (updated):** the gbp tables left the core schema dump on extraction, so
  `scripts/test-in-app.sh` now **pre-migrates them into the restored DB (committed, before
  pest)** via `php artisan migrate --realpath --path=/gbp-src/database/migrations`. New test
  files therefore need **NO** per-test `gbpRunMigrations()` / `beforeEach` — the tables
  pre-exist for both the owner and `app_user` connections. Do NOT add a `beforeEach`
  migration hook: creating tables inside the test transaction hides them from the `app_user`
  RLS connection the cron jobs use → an ACCESS EXCLUSIVE deadlock (a real hang this pass fixed).

---

### Task 1: GbpRating + GbpRelation vocab, star-rating fix, reputation events

**Files:**
- Create: `src/Support/GbpRating.php`
- Create: `src/Support/GbpRelation.php`
- Modify: `src/Services/GbpSyncService.php` (`syncReviews` loop + a private `fireReputationEvents`)
- Test: `tests/GbpRatingTest.php` (new), `tests/GbpReviewEventsTest.php` (new),
  `tests/GbpSyncTest.php` (update the four `star_rating === 0` assertions)

**Interfaces:**
- Produces: `GbpRating::fromGoogle(mixed): int`; `GbpRelation` constants (consumed by T2/T3).

- [ ] **Step 1: Write `GbpRatingTest` (failing).**
```php
<?php
declare(strict_types=1);
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRating;
require_once __DIR__.'/gbp_bootstrap.php';

it('maps Google star enums and numerics to 1..5, else 0', function () {
    expect(GbpRating::fromGoogle('ONE'))->toBe(1)
        ->and(GbpRating::fromGoogle('two'))->toBe(2)
        ->and(GbpRating::fromGoogle('THREE'))->toBe(3)
        ->and(GbpRating::fromGoogle('FOUR'))->toBe(4)
        ->and(GbpRating::fromGoogle('FIVE'))->toBe(5)
        ->and(GbpRating::fromGoogle('5'))->toBe(5)
        ->and(GbpRating::fromGoogle(4))->toBe(4)
        ->and(GbpRating::fromGoogle('STAR_RATING_UNSPECIFIED'))->toBe(0)
        ->and(GbpRating::fromGoogle(null))->toBe(0)
        ->and(GbpRating::fromGoogle(9))->toBe(0);
});
```

- [ ] **Step 2: Create `src/Support/GbpRelation.php`.**
```php
<?php
declare(strict_types=1);
namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges and the
 * outbox event seams. Relation/source/target strings are redeclared here (core
 * link() does not validate them) to keep this Expand pass zero-core. MIRRORS reuses
 * the core App\Support\EntityRelation::MIRRORS string value.
 */
final class GbpRelation
{
    public const PLUGIN_NAMESPACE = 'vb-google-business-profile';

    public const LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location';

    public const REVIEW_SOURCE_TYPE = 'vb-google-business-profile.review';

    public const ROOFTOP_TARGET_TYPE = 'rooftop';

    public const MIRRORS = 'mirrors';

    public const FEED_REVIEW_RECEIVED = 'gbp.review.received';

    public const FEED_REVIEW_LOW_STAR = 'gbp.review.low_star';
}
```

- [ ] **Step 3: Create `src/Support/GbpRating.php`.**
```php
<?php
declare(strict_types=1);
namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

/**
 * Maps Google Business Profile's review star rating — an enum string ONE..FIVE, or
 * occasionally a numeric — to an int 1..5. Anything unknown/unrated → 0 (the prior
 * behavior for genuinely-absent ratings). Fixes the (int)-cast bug that stored 0 for
 * every real (enum) review.
 */
final class GbpRating
{
    /** @var array<string,int> */
    private const ENUM = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    public static function fromGoogle(mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw >= 1 && $raw <= 5 ? $raw : 0;
        }
        if (is_string($raw)) {
            $upper = strtoupper(trim($raw));
            if (isset(self::ENUM[$upper])) {
                return self::ENUM[$upper];
            }
            if (ctype_digit($upper)) {
                $n = (int) $upper;

                return $n >= 1 && $n <= 5 ? $n : 0;
            }
        }

        return 0;
    }
}
```

- [ ] **Step 4: Run `GbpRatingTest` → PASS.** `bash scripts/test-in-app.sh tests/GbpRatingTest.php`

- [ ] **Step 5: Write `GbpReviewEventsTest` (failing).** Mirrors `GbpSyncTest`'s
  connection/location seeders + `Http::fake()`; selectively fakes the two outbox events.
```php
<?php
declare(strict_types=1);
use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
require_once __DIR__.'/gbp_bootstrap.php';

function gbpEvConnection(): Connection {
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
function gbpEvLocation(Connection $c): Location {
    return Location::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $c->id, 'google_location_resource_name' => 'locations/loc-1',
        'google_location_id' => 'loc-1', 'title' => 'Rooftop A', 'selected_for_sync' => true,
    ]);
}
function gbpFakeReviews(array $reviews): void {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['reviews' => $reviews])]);
}

it('fires a low-star task + a feed event when a new 1-2 star review arrives', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpFakeReviews([['name' => '.../reviews/r1', 'reviewId' => 'r1', 'starRating' => 'ONE', 'comment' => 'Bad', 'reviewer' => ['displayName' => 'Jo']]]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT, 'user-9');

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->priority === 'high'
        && str_contains($e->title, '1★') && $e->requestedBy === 'user-9'
        && $e->pluginNamespace === 'vb-google-business-profile');
    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'gbp.review.low_star'
        && $e->sourceType === 'vb-google-business-profile.review');
});

it('fires only a feed event (no task) for a new 4-5 star review', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpFakeReviews([['name' => '.../reviews/r2', 'reviewId' => 'r2', 'starRating' => 'FIVE']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->eventType === 'gbp.review.received');
    Event::assertNotDispatched(TaskRequested::class);
});

it('uses the system actor when no actor id is supplied (cron path)', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpFakeReviews([['name' => '.../reviews/r3', 'reviewId' => 'r3', 'starRating' => 'TWO']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    Event::assertDispatched(TaskRequested::class, fn ($e) => $e->requestedBy === \App\Support\TenantContext::SYSTEM_ACTOR);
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

it('stores the mapped star_rating from the Google enum', function () {
    Event::fake([FeedEventRequested::class, TaskRequested::class]);
    $loc = gbpEvLocation(gbpEvConnection());
    gbpFakeReviews([['name' => '.../reviews/r5', 'reviewId' => 'r5', 'starRating' => 'FOUR']]);

    app(GbpSyncService::class)->syncReviews($loc->id, 'rooftop', PLUGIN_TEST_TENANT);

    expect(Location::find($loc->id)?->reviews()->where('google_review_id', 'r5')->first()?->star_rating)->toBe(4);
});
```

- [ ] **Step 6: Edit `GbpSyncService::syncReviews`.** Add imports (`App\Events\FeedEventRequested`,
  `App\Events\TaskRequested`, `App\Support\TenantContext`, `…\Support\GbpRating`,
  `…\Support\GbpRelation`). In the review loop compute `$rating = GbpRating::fromGoogle($review['starRating'] ?? null);`
  and set `'star_rating' => $rating` in `$values`. Change the insert branch to capture
  the created model and fire events:
```php
$rating = GbpRating::fromGoogle($review['starRating'] ?? null);
// ...$values['star_rating'] = $rating; (replaces the old (int) cast)...
if ($existing !== null) {
    $existing->forceFill($values)->save();
} else {
    $created = Review::query()->withoutGlobalScope(TenantScope::class)->forceCreate($values);
    $this->fireReputationEvents($created, $location, $rating, $actorId);
}
```
  Add the private method:
```php
/**
 * Best-effort reputation events for a newly-inserted review (never fired on re-sync
 * of an already-seen review, so it is idempotent). A feed event for every new review;
 * an additional high-priority TaskRequested for a 1-2 star review. Guarded — an
 * outbox/feed failure never aborts the sync.
 */
private function fireReputationEvents(Review $review, Location $location, int $rating, ?string $actorId): void
{
    $tt = (string) $location->tenant_type;
    $tid = (string) $location->tenant_id;
    $actor = ($actorId !== null && $actorId !== '') ? $actorId : TenantContext::SYSTEM_ACTOR;
    $actorType = ($actorId !== null && $actorId !== '') ? 'user' : 'system';
    $isLowStar = $rating >= 1 && $rating <= 2;
    $starLabel = $rating >= 1 ? $rating.'★' : 'unrated';
    $title = (string) $location->title;

    try {
        event(new FeedEventRequested(
            tenantType: $tt,
            tenantId: $tid,
            actorType: $actorType,
            actorId: $actor,
            sourceType: GbpRelation::REVIEW_SOURCE_TYPE,
            sourceId: (string) $review->id,
            pluginNamespace: GbpRelation::PLUGIN_NAMESPACE,
            eventType: $isLowStar ? GbpRelation::FEED_REVIEW_LOW_STAR : GbpRelation::FEED_REVIEW_RECEIVED,
            summary: "New {$starLabel} Google review at {$title}",
            priority: $isLowStar ? 'high' : 'normal',
            detailPayload: [
                'rating' => $rating,
                'location_id' => (string) $location->id,
                'google_review_id' => (string) $review->google_review_id,
            ],
        ));

        if ($isLowStar) {
            $reviewer = ($review->reviewer_display_name !== null && $review->reviewer_display_name !== '')
                ? $review->reviewer_display_name : 'A Google user';
            $excerpt = ($review->comment !== null && $review->comment !== '')
                ? ' — "'.mb_strimwidth((string) $review->comment, 0, 140, '…').'"' : '';
            event(new TaskRequested(
                pluginNamespace: GbpRelation::PLUGIN_NAMESPACE,
                tenantType: $tt,
                tenantId: $tid,
                requestedBy: $actor,
                title: "Respond to {$rating}★ Google review at {$title}",
                description: "{$reviewer} left a {$rating}★ review{$excerpt}",
                priority: 'high',
            ));
        }
    } catch (\Throwable $e) {
        report($e);
    }
}
```

- [ ] **Step 7: Update `GbpSyncTest` star_rating assertions.** In the "upserts reviews"
  test, `'FIVE'` now stores `5` and `'THREE'` stores `3`: change `->and($r1->star_rating)->toBe(0)`
  (line ~261) to `->toBe(5)`, and `->and($r2->star_rating)->toBe(0)` (line ~272) to
  `->toBe(3)`. Update the two accompanying comments (`'FIVE' is not numeric → …0`).
  Also add `Illuminate\Support\Facades\Event;` and `Event::fake([FeedEventRequested::class,
  TaskRequested::class]);` at the top of each `syncReviews` `it()` block in this file so
  they stay pure service tests (no real outbox). Grep the rest of `tests/` for other
  enum-derived `star_rating`-`0` assertions and fix any found (widget tests that seed
  integer ratings directly are unaffected).

- [ ] **Step 8: Run the review suites → GREEN.**
  `bash scripts/test-in-app.sh tests/GbpReviewEventsTest.php` and `.../GbpSyncTest.php`.

- [ ] **Step 9: Commit.** `feat(events): map Google star enum + fire reputation task/feed on new reviews`

---

### Task 2: location → rooftop MIRRORS entity_references edge

**Files:**
- Modify: `src/Services/GbpSyncService.php` (`syncLocations` loop + a private `linkLocationToRooftop`)
- Test: `tests/GbpLocationLinkTest.php` (new)

**Interfaces:**
- Consumes: `GbpRelation` (Task 1); `App\Support\EntityReferenceService`.

- [ ] **Step 1: Write `GbpLocationLinkTest` (failing).** Reuse the `Http::fake()` +
  connection seeder shape from `GbpSyncTest`; assert on `App\Support\EntityReferenceService`.
```php
<?php
declare(strict_types=1);
use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;
require_once __DIR__.'/gbp_bootstrap.php';

function gbpLinkConnection(): Connection {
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
function gbpLinkFake(): void {
    app()->instance(\App\Plugins\PluginSettings::class, new class extends \App\Plugins\PluginSettings {
        public function resolve(string $slug): array { return []; }
    });
    Http::fake(['mybusinessbusinessinformation.googleapis.com/*' => Http::response([
        'locations' => [['name' => 'accounts/acc-1/locations/loc-1', 'title' => 'Rooftop A']],
    ])]);
}

it('links a newly-synced location to its rooftop with a mirrors edge', function () {
    $conn = gbpLinkConnection();
    gbpLinkFake();

    app(GbpSyncService::class)->syncLocations($conn);

    $loc = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    $edges = app(EntityReferenceService::class)->forSource('rooftop', PLUGIN_TEST_TENANT, GbpRelation::LOCATION_SOURCE_TYPE, $loc->id);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('rooftop')
        ->and($edges[0]['target_id'])->toBe(PLUGIN_TEST_TENANT)
        ->and($edges[0]['relation'])->toBe(GbpRelation::MIRRORS);

    // Discoverable from the rooftop side.
    $fromTarget = app(EntityReferenceService::class)->forTarget('rooftop', PLUGIN_TEST_TENANT, 'rooftop', PLUGIN_TEST_TENANT);
    expect(collect($fromTarget)->pluck('source_id'))->toContain($loc->id);
});

it('does not duplicate the mirrors edge on re-sync (idempotent)', function () {
    $conn = gbpLinkConnection();
    gbpLinkFake();

    app(GbpSyncService::class)->syncLocations($conn);
    app(GbpSyncService::class)->syncLocations($conn);

    $loc = Location::withoutTenantScope()->where('google_location_id', 'loc-1')->firstOrFail();
    expect(app(EntityReferenceService::class)->forSource('rooftop', PLUGIN_TEST_TENANT, GbpRelation::LOCATION_SOURCE_TYPE, $loc->id))->toHaveCount(1);
});
```
  (Confirm `forTarget`'s returned row shape includes `source_id`; if the projection
  differs, assert on `forSource` count only and drop the `forTarget` block.)

- [ ] **Step 2: Run → FAIL** (no edge created yet).

- [ ] **Step 3: Edit `GbpSyncService::syncLocations`.** Add `use App\Support\EntityReferenceService;`
  and `use …\Support\GbpRelation;`. Capture the upserted model and link:
```php
if ($existing !== null) {
    $existing->forceFill($values)->save();
    $locationRow = $existing;
} else {
    $locationRow = Location::query()->withoutGlobalScope(TenantScope::class)->forceCreate($values);
}
$this->linkLocationToRooftop($locationRow);
```
  Add the private method:
```php
/**
 * Best-effort: materialize the de-facto join between a mirrored Google location and
 * its rooftop tenant as an entity_references edge, so any sibling can discover a
 * rooftop's GBP locations (forTarget('rooftop', tid)) without importing gbp models.
 * Idempotent (unique 7-tuple index); guarded so a link failure never aborts the sync.
 */
private function linkLocationToRooftop(Location $location): void
{
    try {
        app(EntityReferenceService::class)->link(
            (string) $location->tenant_type,
            (string) $location->tenant_id,
            GbpRelation::LOCATION_SOURCE_TYPE,
            (string) $location->id,
            GbpRelation::ROOFTOP_TARGET_TYPE,
            (string) $location->tenant_id,
            GbpRelation::MIRRORS,
        );
    } catch (\Throwable $e) {
        report($e);
    }
}
```

- [ ] **Step 4: Run `GbpLocationLinkTest` + `GbpSyncTest` → GREEN.**

- [ ] **Step 5: Commit.** `feat(linking): mirror synced locations to their rooftop via entity_references`

---

### Task 3: GbpDirectory outbound read seam

**Files:**
- Create: `src/GbpDirectory.php`
- Modify: `src/GoogleBusinessProfileServiceProvider.php` (`register()` singleton bind)
- Test: `tests/GbpDirectoryTest.php` (new)

**Interfaces:**
- Produces: `GbpDirectory::reputationSummary($tt,$tid)`, `::locationsFor($tt,$tid)` —
  the sanctioned PII-free read surface for siblings.

- [ ] **Step 1: Write `GbpDirectoryTest` (failing).**
```php
<?php
declare(strict_types=1);
use Vctrs\Plugins\VbGoogleBusinessProfile\GbpDirectory;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
require_once __DIR__.'/gbp_bootstrap.php';

function gbpDirSeed(string $tenant): Location {
    $loc = Location::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => $tenant,
        'connection_id' => (string) \Illuminate\Support\Str::uuid(),
        'google_location_resource_name' => 'locations/x', 'google_location_id' => 'x',
        'title' => 'Rooftop A', 'primary_category' => 'Car Dealer', 'selected_for_sync' => true,
    ]);
    foreach ([['5', 'Thanks', now()], ['1', null, now()]] as [$rating, $reply, $when]) {
        Review::withoutTenantScope()->create([
            'tenant_type' => 'rooftop', 'tenant_id' => $tenant, 'location_id' => $loc->id,
            'google_review_resource_name' => 'r', 'google_review_id' => (string) \Illuminate\Support\Str::uuid(),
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
```
  (The singleton test may be folded into an existing feature test if a fresh boot is
  heavy; the implementer may bind-assert inside `GbpTest`'s booted context instead.)

- [ ] **Step 2: Run → FAIL** (class missing).

- [ ] **Step 3: Create `src/GbpDirectory.php`.**
```php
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
```

- [ ] **Step 4: Bind the singleton in `GoogleBusinessProfileServiceProvider::register()`.**
  Add `use Vctrs\Plugins\VbGoogleBusinessProfile\GbpDirectory;` and, alongside the existing
  singletons, `app()->singleton(GbpDirectory::class);`.

- [ ] **Step 5: Run `GbpDirectoryTest` → GREEN.**

- [ ] **Step 6: Commit.** `feat(directory): PII-free GbpDirectory reputation/location read seam`

---

### Task 4: UI low-star badge + build

**Files:**
- Modify: `ui/entry.tsx` (Reviews list: "Needs attention" badge on low-star unreplied rows)
- Test: `ui/__tests__/entry.test.tsx` (add badge cases)

**Interfaces:** Consumes the now-correct `starRating` (Task 1) already on the `Review` type.

- [ ] **Step 1: Add a failing vitest case.** Render the app with a mocked `/gbp/reviews`
  returning one `starRating: 1, replyComment: null` review and one `starRating: 5` review;
  assert exactly one `[data-testid="gbp-low-star"]` badge (on the 1-star, unreplied row).
  Mirror the existing `entry.test.tsx` mount/mock harness.

- [ ] **Step 2: Add the badge in the Reviews card.** In the review row header (near
  `RatingStars`), when `review.starRating >= 1 && review.starRating <= 2 && !review.replyComment`,
  render a small badge:
```tsx
(review.starRating >= 1 && review.starRating <= 2 && !review.replyComment) &&
  R.createElement(Badge, { variant: 'destructive', 'data-testid': 'gbp-low-star' }, 'Needs attention'),
```

- [ ] **Step 3: Run vitest → GREEN.** `npm test` (or the repo's vitest command).

- [ ] **Step 4: Build.** `npm run build` — succeeds; **do not `git add dist/`.**

- [ ] **Step 5: Commit.** `feat(ui): flag low-star unreplied reviews needing attention` (only `ui/` sources).

---

## Final Gate (controller, not a task)
- Bump `manifest.json` `version` 1.0.0 → 1.1.0 (author already "Angus Fox").
- Prepend `CHANGELOG.md` `## [1.1.0] - 2026-08-05` — Added (reputation TaskRequested/
  FeedEventRequested on new reviews; GbpDirectory read seam; location→rooftop mirrors
  edge; low-star UI badge), Fixed (star-rating enum→int parse — sentiment widget +
  average rating now reflect real ratings), Changed (none externally-breaking).
- Full PHP suite via `bash scripts/test-in-app.sh` incl. `SignedInstallBootTest` +
  `SigningByteCompatTest` against the v1.1.0 zip; vitest; `npm run build`; `dist/` not committed.
- Firewall audit empty. Whole-branch Opus review (`8dc2e38..HEAD`).
