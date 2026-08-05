# vb-google-business-profile Expand — Reputation Events + Linking (design)

**Date:** 2026-08-05 · **Plugin 7/8 of the Marketplace Expand phase.**
**Ships:** v1.1.0 · **Namespace:** `Vctrs\Plugins\VbGoogleBusinessProfile` · `distribution: extracted`, `enabledByDefault: true`.

## Goal

Turn gbp from a read-only island into an integrated reputation surface —
**without any change to the host core tree** (firewall: `git -C ../../vctrbase-php
status --porcelain` empty after every task). Three additive capabilities plus one
real bug fix, all in-plugin:

1. **Reputation events** — surface Google reviews into the platform's task and feed
   systems as they arrive.
2. **`GbpDirectory` outbound read seam** — the first thing gbp exposes to sibling
   plugins: a PII-free reputation/location read surface.
3. **`location → rooftop 'mirrors'` entity_references edge** — the first real
   consumer of the core `entity_references` primitive; lets any sibling discover a
   rooftop's GBP locations without importing gbp models.
4. **Star-rating parse fix** (bug fix, owner-approved) — `syncReviews` currently
   `(int)`-casts Google's `ONE`..`FIVE` enum → stores `star_rating = 0` for every
   real review, breaking the `reviewSentiment` widget and leaving escalation no
   rating to key on. Map the enum (and numeric) to `1..5`.

### Owner-approved scope decisions (2026-08-05)
- Scope = **Linking + reputation events** (not the heavier write-back / AI-reply bite).
- Linking shape = **Events + Directory + rooftop MIRRORS edge** (fullest zero-core).
- Star rating = **fix the enum→int parse in sync** (real bug fix; updates the four
  1:1-port tests that assert `star_rating === 0`; recorded in CHANGELOG).
- Review→staff attribution **excluded** (policy-sensitive; deferred).

## Non-goals / deferred (backlog)
- NAP write-back to Google, AI-assisted reply drafting, Cars-for-Sale inventory feed
  (the heavier "bigger integration bite" — not this pass).
- Review→staff attribution (Google prohibits soliciting employee names; inference-only,
  deferred).
- SLA-timer escalation of *stale unreplied* reviews (needs a scheduler + alert-sent
  ledger; this pass escalates on **new-arrival** only, which is idempotent for free).
- `outreach_task_id` backlink onto the review (needs tasks-side write-back — same
  deferred pattern as warranty-recall).
- A core canonical rooftop-location / NAP entity (shared-core candidate; would make a
  richer link target than the rooftop tenant id).

## Verified host seams (against core `dda744c` = local master)
- `App\Support\EntityReferenceService::link($tt,$tid,$srcType,$srcId,$tgtType,$tgtId,$relation,$createdBy=null): string`
  — idempotent (unique 7-tuple index); `forSource`, `forTarget`, `resolveManyForSources`, `unlink`.
- `App\Events\TaskRequested(pluginNamespace, tenantType, tenantId, requestedBy, title, description=null, priority='normal', assignedTo=null, assigneeName=null, department=null, dueAt=null, traceId='')` — `Outboxed`.
- `App\Events\FeedEventRequested(tenantType, tenantId, actorType, actorId, sourceType, sourceId, pluginNamespace, eventType, summary, priority='normal', tags=[], detailPayload=[], traceId='')` — `Outboxed`.
- `App\Support\TenantContext::SYSTEM_ACTOR` (cron actor), `->userId()`.
- Directory-seam template = `OemCertDirectory` / `InventoryDirectory` (array-returning,
  explicit `where('tenant_type'/'tenant_id')`, `withoutGlobalScope(TenantScope::class)`,
  PII-free `SAFE_FIELDS`, singleton-bound in `register()`).
- **No sibling store/location entity exists** — inventory-hub is vehicles-only; core
  `rooftops` is name-only (no NAP). Hence the MIRRORS edge targets the rooftop tenant
  id, and there is no vehicle/location picker to build.

## Architecture

All work lands in `GbpSyncService` (the one place reviews/locations are written — used
by both the per-tenant cron jobs and the manual sync endpoints), plus two new support
classes, one new directory, and a light UI badge. No migration (no new columns), no
route changes for linking (the edge is automatic), no new permission.

### Plugin-local vocabulary — `src/Support/GbpRelation.php`
Mirrors the `LookerRelation`/`LoanerRelation` zero-core pattern (core `link()` does not
validate the relation string, so redeclaring keeps the pass self-contained):
```
LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location'
REVIEW_SOURCE_TYPE   = 'vb-google-business-profile.review'
ROOFTOP_TARGET_TYPE  = 'rooftop'
MIRRORS              = 'mirrors'          // reuses core EntityRelation::MIRRORS value
PLUGIN_NAMESPACE     = 'vb-google-business-profile'
FEED_REVIEW_RECEIVED = 'gbp.review.received'
FEED_REVIEW_LOW_STAR = 'gbp.review.low_star'
```

### Star-rating mapper — `src/Support/GbpRating.php`
`fromGoogle(mixed $raw): int` — `ONE..FIVE` (case-insensitive) → `1..5`; a numeric
string/int `'1'..'5'` → its int; anything else → `0` (unknown/unrated, current
behavior for genuinely-absent ratings). Pure, no deps. Used by `syncReviews` to store
the correct `star_rating`, and by escalation to decide low-star.

### Reputation events — in `GbpSyncService::syncReviews`
On the **new-insert branch only** (`$existing === null`) — the natural idempotency
gate, so an hourly re-sync never re-fires for an already-seen review:
- **Always** fire `FeedEventRequested` (`gbp.review.received`, summary
  `"New {n}★ Google review at {location title}"`, `detailPayload` with rating +
  google_review_id + location_id, `sourceType = REVIEW_SOURCE_TYPE`, `sourceId =
  review id`, `actorType = 'user'|'system'`, `actorId = $actorId ?: SYSTEM_ACTOR`).
- When the mapped rating is **1 or 2**, additionally fire `TaskRequested`
  (`title = "Respond to {n}★ Google review"`, `description` referencing the location
  title + reviewer + comment excerpt, `priority = 'high'`, `requestedBy = $actorId ?:
  SYSTEM_ACTOR`, `pluginNamespace = PLUGIN_NAMESPACE`).
- Both wrapped in a `try/catch (\Throwable) { report($e); }` **best-effort** guard so a
  feed/outbox failure never aborts the sync. (This guard also keeps the existing
  unit sync-tests green — they call `syncReviews` without an active outbox listener;
  any dispatch failure is swallowed.)
- Actor: cron passes no `$actorId` (`ReviewsSyncJob`), so `SYSTEM_ACTOR`; the manual
  endpoint passes the user id. Events carry explicit tenant ids → correct under both
  cron `SystemContext` and request `TenantContext`.

### location → rooftop MIRRORS edge — in `GbpSyncService::syncLocations`
After each location upsert, best-effort `link(tt, tid, LOCATION_SOURCE_TYPE,
$location->id, ROOFTOP_TARGET_TYPE, tid, MIRRORS, $actorId)`. Idempotent (unique index),
guarded. `forTarget('rooftop', tid, ...)` then yields all of a rooftop's GBP locations.
No cleanup on disconnect (locations are intentionally retained on disconnect, so the
edge is retained with them — consistent with the ownership-on-disconnect posture).

### `GbpDirectory` outbound read seam — `src/GbpDirectory.php` (singleton-bound)
PII-free (no reviewer names/photos, no tokens), explicit tenant scope, array-returning:
- `reputationSummary($tt,$tid): array` → `['connectedLocations'=>int,
  'unrepliedReviews'=>int, 'averageRating90d'=>?float]` (avg over `star_rating >= 1`
  in the last 90 days, null when none — correct now that star_rating is fixed).
- `locationsFor($tt,$tid): array` → `list<['id','title','primaryCategory','googleLocationId']>`
  (`SAFE_FIELDS`; business data only). Bound in `GoogleBusinessProfileServiceProvider::register()`.

### UI — `ui/entry.tsx` (light)
The star fix is automatic in the existing `RatingStars` / average-rating / sentiment
widget (no UI code needed — they start rendering correctly). One additive affordance:
a **"Needs attention"** badge on Reviews-list rows where `starRating >= 1 && starRating
<= 2 && !replyComment` — the visible counterpart to the backend low-star escalation.
vitest covers it; `dist/` is rebuilt but **not committed**.

## Testing (harness: `bash scripts/test-in-app.sh [path]`)
- Unit sync tests (`GbpSyncTest`) autoload plugin classes + use `Http::fake()` for
  Google + real tables; **update the four assertions that expect `star_rating === 0`**
  for enum inputs to the mapped `1..5`.
- New event tests: `Event::fake([TaskRequested::class, FeedEventRequested::class])`,
  fake a reviews response, assert (a) a new `ONE`/`TWO` review dispatches both a
  `TaskRequested` (priority high) and a `FeedEventRequested`; (b) a new `FIVE` review
  dispatches only the feed event; (c) a re-sync of an already-seen review dispatches
  nothing (idempotent); (d) `GbpRating::fromGoogle` mapping table.
- Edge tests: a new location creates exactly one `mirrors` edge to the rooftop tenant
  id; a re-sync does not duplicate; `forTarget('rooftop', tid)` resolves it.
- Directory tests: `reputationSummary` counts + 90d average; `locationsFor` PII-free
  projection; cross-tenant isolation; bound as a singleton.
- UI vitest: the badge shows only on low-star unreplied rows.
- Regression: full suite + `SignedInstallBootTest` + `SigningByteCompatTest` green
  against the v1.1.0 zip.

## Firewall
ZERO edits to `/home/carmelo/Work/VCTRS/vctrbase-php`. All new files + tests + docs live
in the plugin repo (firewall-exempt). Audited empty after every task.
