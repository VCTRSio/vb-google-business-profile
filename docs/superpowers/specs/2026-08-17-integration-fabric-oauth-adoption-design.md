# vb-google-business-profile — Integration Fabric + core-OAuth adoption

Date: 2026-08-17 · Target version: **v1.2.0** · Base: `main`/`origin` @ `v1.1.1` (`d36ec69`)
Host core: `vctrbase-php` @ `f7ad1f7` (post-`rc.2`, Integration Fabric + OAuth subsystem live)

## Goal

Adopt the now-shipped core **Integration Fabric** and **OAuth subsystem** so a silent or
failing gbp integration is visible to the core Health Monitor, and gbp's hand-rolled OAuth
token machinery is replaced by the sanctioned core seams. Plus two owed hygiene items.

Owner decisions (2026-08-17):
- **Full auth adoption** — route the entire OAuth flow (storage, PKCE, exchange, refresh)
  through core. No data/token migration is required (no live users).
- **Service-level** Fabric recording of **all three** syncs incl. nightly performance.
- **v1.2.0** minor bump. Drop the per-user callback check (adopt core's state-is-capability
  posture). Performance-history retention stays **out of scope**.

**Firewall: ZERO `vctrbase-php` core edits.** All work lands in the plugin repo; every task
audits `git -C ../../vctrbase-php status --porcelain` EMPTY.

## What core provides (verified at `f7ad1f7`)

- `integration_runs` table — in the committed schema dump (`docker/postgres/init/01-schema.sql`),
  FORCE-RLS + identity/overdue indexes. `App\Models\IntegrationRun` with
  `succeed(array $stats, ?int $cadenceSeconds)` / `fail(string|Throwable, ?int $cadenceSeconds)`
  (cadence arms `expected_next_at`; null excludes from overdue detection).
- `App\Support\Integration\IntegrationRunRecorder::start($integrationType, ?$targetRef, ?$triggeredBy)`
  → `IntegrationRun` (auto-stamps tenant via `BelongsToTenant`). `overdueAcrossTenants()` +
  the `integrations:health-sweep` command consume it.
- OAuth subsystem: `App\Models\OAuthConnection` (BYOK; encrypted `secrets{client_secret,
  access_token,refresh_token}`, `token_expires_at`, `scopes`, `provider_account_id`, `status`),
  `App\Models\OAuthAuthorizationRequest` (PKCE state), `App\Support\OAuth\OAuthConnectionManager`
  (`beginAuthorization`, `handleCallback`, `accessToken`, `refresh` — the last two record their
  own `oauth_token_refresh` Fabric run), `OAuthProviderRegistry` (singleton), `OAuthProvider`
  interface, `Pkce`. `oauth_connections` + `oauth_authorization_requests` are in the schema dump
  with FORCE-RLS. `oauth:refresh-due` cross-tenant proactively refreshes connected connections.
- Precedents: `plugins/inventory-hub/src/Jobs/FeedPollJob.php` and
  `plugins/context-hub/src/Jobs/RunSyndicationJob.php` each wrap their sync in
  `start()→succeed()/fail()` with a cadence armed on **both** success and failure.

Two gaps that shape the design (neither requires a core edit; both recorded as residuals):
- **No Google provider** exists (only `FakeOAuthProvider`) — gbp authors + registers its own.
- **Generic `beginAuthorization` omits Google's `access_type=offline`/`prompt=consent`** — gbp
  appends these to the returned URL (core has no per-provider authorize-param hook yet).
- **`oauth:refresh-due` and `integrations:health-sweep` are not scheduled** in core — a host-ops
  responsibility; gbp's on-demand refresh records runs regardless.

## Target architecture

### OAuth storage
- **One core `OAuthConnection` per OAuth grant.** Created at connect-begin, `provider='google'`,
  `client_id` + `secrets.client_secret` seeded from the app-wide `GOOGLE_CLIENT_ID/SECRET` env
  (core's BYOK storage, env-sourced — no new UI), `scopes=['https://www.googleapis.com/auth/business.manage']`.
  Token pair + `token_expires_at` land here after callback; `status` `configuring`→`connected`.
- **gbp `Connection` (`google_business_profile_connections`) becomes a thin domain record.**
  - KEEP: `google_account_id/resource_name/name`, `granted_scopes_json`, `connected_by`,
    `last_locations_synced_at/last_reviews_synced_at/last_reporting_synced_at`, `status`
    (gbp domain status: `active`/`disconnected`).
  - ADD: `oauth_connection_id` (uuid, nullable, indexed; no DB-level FK — matches gbp's existing
    no-constraint style) + `oauthConnection()` `belongsTo(App\Models\OAuthConnection)` relation.
  - DROP: `access_token_encrypted`, `refresh_token_encrypted`, `access_token_expires_at`.
  - `Location.connection_id` → gbp `Connection` wiring is unchanged.
- **Multi-account grant** (one token manages N Google accounts): N gbp `Connection` rows share
  one `oauth_connection_id`; a single refresh on the shared `OAuthConnection` covers all.
- **Removed:** `google_business_profile_oauth_states` table, `OauthState` model, `GoogleOAuthClient`
  (its endpoint/scope constants + token-response parsing fold into the new provider), and
  `GbpSyncService::consumeOauthState`.

### OAuth flow (`OauthController` + `GbpSyncService`)
- **connect-begin** (`getConnectPath`, gated `gbp.connect.rooftop`): keep rooftop gate + the
  env-credentials-present 422 stub. Then create the `OAuthConnection`, call
  `$manager->beginAuthorization($conn, $gbpCallbackUrl)`, **append**
  `&access_type=offline&prompt=consent&include_granted_scopes=true` to the returned URL, and
  return `{authorizeUrl}` in the `ApiResponse` envelope.
- **callback** (public `GET /integrations/google-business-profile/callback`, web+auth, no tenant mw):
  `$conn = $manager->handleCallback($state, $code)` (resolves tenant from the auth-request row,
  exchanges, stores tokens, single-uses state). Guard: if `empty($conn->secrets['refresh_token'])`
  redirect `?error=missing_refresh_token`. Then, under the connection's tenant,
  `$token = $manager->accessToken($conn)` → `listAccounts` → create N gbp `Connection` rows
  (`oauth_connection_id = $conn->id`) → per-account initial `syncLocations` (failures swallowed +
  counted, existing structured `Log::warning`) → same `?connected=1&connections=…&locationSyncs…`
  redirect. **The per-user check is dropped** (core's `oauth_authorization_requests` has no
  `user_id`; single-use tenant-bound state is the capability). Outer try/catch → graceful
  dashboard error redirect (unchanged contract).
- **token access** (`getFreshAccessToken(Connection $c)`): returns
  `app(OAuthConnectionManager::class)->accessToken($c->oauthConnection)`. Removes gbp's
  `REFRESH_SKEW_SECONDS` + `GoogleOAuthClient::refreshToken` + manual re-encrypt. Every stale-token
  refresh is now recorded as an `oauth_token_refresh` Fabric run by core — **token-refresh health
  monitoring comes for free**. `ReviewController` reply/delete callers are unchanged (they call
  `getFreshAccessToken`).

### Google provider
- New `Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider implements
  App\Support\OAuth\OAuthProvider`: `key()='google'`, `authorizationEndpoint()`/`tokenEndpoint()`
  (Google URLs, from the old `GoogleOAuthClient` constants), `defaultScopes()=['…/business.manage']`,
  `parseTokenResponse()` → `{access_token, refresh_token?, expires_in?, scope?}`.
- Registered into the `OAuthProviderRegistry` singleton in
  `GoogleBusinessProfileServiceProvider::register()` (`app(OAuthProviderRegistry::class)->register(new GoogleOAuthProvider)`).

### Fabric run recording (service-level)
- In `GbpSyncService`, alongside the existing `sync_runs` open/close (dual-write: detailed audit +
  health signal), wrap each of `syncLocations`/`syncReviews`/`syncPerformance`:
  ```
  $fabric = app(IntegrationRunRecorder::class)->start($type, $targetRef, $triggeredBy);
  try { … ; $fabric->succeed($stats, $cadence); }
  catch (Throwable $e) { $fabric->fail($e, $cadence); throw $e; }
  ```
  | sync | integration_type | target_ref | cadence (s) |
  |---|---|---|---|
  | locations | `gbp_locations_sync` | connection id | 21600 (6h) |
  | reviews | `gbp_reviews_sync` | location id | 3600 (1h) |
  | performance | `gbp_performance_sync` | location id | 86400 (24h) |
  - `triggered_by` = the `$actorId` when present, else `'schedule'`. Cadence armed on both
    success and failure. Captures cron + manual-endpoint + OAuth-callback syncs. The run is opened
    in the same tenant scope the sync already runs under (`IntegrationRun::create` auto-stamps via
    `BelongsToTenant`; cron jobs run per-tenant, so RLS/tenant columns are correct).
  - `stats`: locations `{locationsSynced}`; reviews `{reviewsSynced}`; performance `{metricRowsSynced}`
    — no secret material.

### Hygiene
- `GbpRelation::MIRRORS` → `App\Support\EntityRelation::MIRRORS` (byte-identical `'mirrors'`;
  a no-op on disk). Other `GbpRelation` consts (source/target types, feed event types) have no
  core equivalent and stay plugin-local.
- **StaffDirectory 3-arg mock item is a confirmed no-op** — the plugin references `StaffDirectory`
  nowhere (staff attribution was excluded from v1.1.0 by Google policy). Nothing to fix.

## Error handling / invariants
- Firewall: zero core edits, audited EMPTY after every task.
- All new/altered writes preserve tenant scoping + fail-closed FORCE-RLS. No new tenant table is
  added (the altered `google_business_profile_connections` retains its RLS; `integration_runs`,
  `oauth_connections`, `oauth_authorization_requests` are core-owned + already RLS'd).
- Fabric recording is additive and non-fatal-shaped like the existing event emission: a run open
  failure must not mask the real sync outcome (mirror precedent — the run wraps the try/catch, and
  `fail()` precedes the re-throw).
- Secrets: no token/secret ever enters `integration_runs.stats`, `error_message`, logs, or URLs.
- Callback remains a public route returning graceful redirects (never a 500) for
  attacker-triggerable states.

## Testing
- Full plugin Pest suite green (incl. `SignedInstallBootTest` + `SigningByteCompatTest`) + vitest +
  `npm run build`. Harness: `bash scripts/test-in-app.sh [path]`, mounting a throwaway
  `vctrbase-php-gbp-test` worktree **on core `f7ad1f7`** (recreate from `dda744c`); plugin tables
  pre-migrated COMMITTED before Pest (no `beforeEach` migration hook — avoids the app_user RLS
  CREATE-TABLE deadlock).
- Test rework: connect/callback (`GbpConnectTest`) onto core manager + `Http::fake` of Google
  token/API endpoints; `GbpOAuthClientTest` → `GoogleOAuthProviderTest`; `GbpSyncTest`/`GbpCronTest`
  token path → core `accessToken`; new Fabric-run assertions (a succeeded/failed `IntegrationRun`
  with correct `integration_type`/`target_ref`/`expected_next_at`, no secrets in `stats`);
  `GbpMigrationsTest`/`GbpRlsIsolationTest` for the altered connections table + dropped oauth_states.

## SDD task order
1. **Hygiene** — `GbpRelation::MIRRORS` → `EntityRelation::MIRRORS` (+ assert).
2. **Fabric sync-run wrap** — service-level recording of the three syncs with cadence + tests.
3. **GoogleOAuthProvider** — implement + register in the provider registry + tests.
4. **Connection re-plumb** — alter/drop migration (add `oauth_connection_id`, drop token cols,
   drop `oauth_states`), model update (`oauthConnection()` relation, casts/hidden), + migration/RLS tests.
5. **OAuth flow rewrite** (depends 3+4) — `OauthController` begin/callback + `GbpSyncService`
   `getFreshAccessToken`/account-creation onto core manager; remove `GoogleOAuthClient`,
   `OauthState`, `consumeOauthState`; full connect/callback/sync/cron test rework.
6. **Release prep** — manifest `1.1.1`→`1.2.0` + CHANGELOG `[1.2.0]` Added/Changed/Removed.

## Residuals / handoff (NOT gbp work)
- **Host-ops:** schedule core `oauth:refresh-due` (proactive refresh) and `integrations:health-sweep`
  (silence sweep) — they exist but are unscheduled. gbp's on-demand refresh records runs regardless.
- **Deferred core enhancement:** add `OAuthProvider::authorizeParams()` so Google's offline-access
  params live in the provider instead of being appended by gbp's controller.
- **Release gates (owner):** halt at READY-TO-RELEASE; host must DEPLOY core rc4+ before extracted
  gbp can call these seams. Then owner Touchpoint-5 batched release (build-zip + angus-sign + publish).
- Still-open product items from the research doc (unchanged): NAP write-back, AI reply drafting,
  Cars-for-Sale feed, SLA-timer escalation of stale unreplied reviews, performance-history retention.
