# Changelog

All notable changes to Google Business Profile are documented here.

## [1.2.1] - 2026-08-19

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Entity-type constant now aliases core.** `GbpRelation::ROOFTOP_TARGET_TYPE` references
  `App\Support\EntityType::ROOFTOP` instead of redeclaring the string literal. The value is
  byte-identical to what is already stored in `entity_references`, so this is a no-op on
  disk — no migration required. The `*_SOURCE_TYPE` and `FEED_*` constants remain literals:
  plugin-owned source types and feed-event names are namespaced to this plugin and have no
  core registry entry, since `EntityType` catalogs the shared cross-plugin nouns rather than
  each plugin's own row types.

### Fixed

- **Corrects an inaccurate note shipped in earlier releases.** `GbpRelation`'s docblock stated
  that core had no equivalent for its source/target-type strings. That was wrong for
  `ROOFTOP_TARGET_TYPE`: `App\Support\EntityType` already existed and simply had no adopters
  anywhere in core or the plugin fleet. Documentation only — the prior code was correct and no
  stored data was ever affected.

### Added

- `GbpRelationTest` gains coverage pinning the literal on-disk entity-type strings, asserting
  the `EntityType` aliasing, and asserting the plugin-owned source types are correctly *absent*
  from the core registry.

## [1.2.0] - 2026-08-17

### Added
- Integration Fabric — every locations, reviews, and performance sync is now
  recorded as a core `integration_runs` row (`gbp_locations_sync` /
  `gbp_reviews_sync` / `gbp_performance_sync`) with a cadence (6h / 1h / 24h) armed
  on both success and failure, so a silent or failing gbp integration surfaces via
  the host Health Monitor. OAuth token refreshes are recorded as
  `oauth_token_refresh` runs by the core OAuth manager.
- Google OAuth provider registered with the core OAuth provider registry.

### Changed
- OAuth fully adopts the core OAuth subsystem: connections, PKCE state, token
  exchange, and refresh now run through `App\Support\OAuth\OAuthConnectionManager`
  and the core `oauth_connections` / `oauth_authorization_requests` tables. A gbp
  `Connection` is now a thin domain record referencing its OAuth grant via
  `oauth_connection_id`. The connect callback no longer performs a per-user match
  (the single-use, tenant-bound authorization state is the capability, matching
  core's own OAuth callback).
- `GbpRelation::MIRRORS` now references the canonical `App\Support\EntityRelation::MIRRORS`.

### Removed
- The hand-rolled `GoogleOAuthClient`, the `google_business_profile_oauth_states`
  table + `OauthState` model, and the encrypted token columns on
  `google_business_profile_connections` (tokens now live on the core OAuthConnection).

## [1.1.1] - 2026-08-05

### Fixed
- Concurrent review double-insert / double-fire — a cron sync and a manual sync of
  the same location could both see a review as new, both insert it, and both fire
  its `FeedEventRequested` / `TaskRequested` events. Reviews now carry a unique
  `(tenant_id, google_review_id)` index, and `syncReviews` upserts atomically
  (`firstOrCreate`), firing the reputation events only for the call that actually
  created the row (`wasRecentlyCreated`) — so a raced review is stored once and its
  events fire once.

### Changed
- `scripts/test-in-app.sh` now fails loudly on a genuine plugin-migration error
  instead of swallowing it (`|| true` removed from the plugin pre-migrate step); an
  already-applied, idempotent re-run still exits success.

## [1.1.0] - 2026-08-05

### Added
- Reputation events — when a review is first mirrored, gbp raises a
  `FeedEventRequested` activity-feed event (`gbp.review.received`, or
  `gbp.review.low_star` for 1–2★), and additionally a high-priority `TaskRequested`
  ("Respond to N★ Google review at …") for a new 1–2★ review, so the platform's
  task and activity systems surface unhappy customers as they arrive. Events fire
  once, only on a genuinely-new review (idempotent across the hourly re-sync), and
  are best-effort — a feed/outbox failure never disrupts a sync.
- `GbpDirectory` — the first outbound read seam gbp exposes to sibling plugins: a
  PII-free, tenant-scoped `reputationSummary()` (connected locations, unreplied
  reviews, 90-day average rating) and `locationsFor()` (id / title / category /
  Google location id), bound as a singleton.
- Location↔rooftop linking — each synced location is linked to its rooftop via the
  host `entity_references` table (relation `mirrors`), so any plugin can discover a
  rooftop's Google locations (`forTarget('rooftop', …)`) without importing gbp.

### Fixed
- Review star ratings — `syncReviews` previously `(int)`-cast Google's `ONE`…`FIVE`
  star **enum**, storing `0` for every real review; ratings are now mapped to `1…5`.
  This repairs the review-sentiment widget, the average-rating stat, and the star
  display, all of which read `star_rating`.

## [1.0.0] - 2026-07-14

### Added
- First-party PHP-native plugin scaffold extracted from the VCTRbase monorepo
  (`plugins/google-business-profile`), reshaped as a standalone signed release repo
  in the `Vctrs\Plugins\VbGoogleBusinessProfile` namespace (kebab-cases to the
  install slug `vb-google-business-profile`, which the host's `RuntimeAutoloader`
  maps for autoloading).
- Connections — OAuth2 authorization-code link to a Google account with an
  encrypted token store and disconnect (`Connection`, `ConnectionController`,
  `OauthController`).
- Locations — sync business locations and select which are managed (`Location`,
  `LocationController`).
- Reviews — pull, reply to, and delete replies for location reviews (`Review`,
  `ReviewController`).
- Reporting — daily performance metrics and keyword impressions for the overview
  and reporting screens (`PerformanceMetric`, `ReportingController`).
- Sync engine — three per-tenant scheduled jobs (locations 6-hourly, reviews
  hourly, performance nightly) plus on-demand sync, tracked in `SyncRun`
  (`GbpSyncService`).
- Overview page and four dashboard widgets.
- Release tooling copied from the vb-prana-buzz skeleton: signed release artifact
  via `tools/sign.php` + `tools/verify.php`.
