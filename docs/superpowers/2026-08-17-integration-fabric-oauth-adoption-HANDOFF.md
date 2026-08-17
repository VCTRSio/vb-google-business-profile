# Handoff — gbp Integration Fabric + core-OAuth adoption (v1.2.0)

**Status: RELEASED 2026-08-17.** Merged to `main` (`f355bed`), pushed, tagged `v1.2.0`,
angus-signed by CI, published to the marketplace. Owner authorized release in-session
(gbp only; signed + authored by Angus Fox).

Release facts: GitHub Release `v1.2.0` (CI run 32068495712, angus-signed, `keyId angusfox-ed25519-2026`);
artifact `vb-google-business-profile-1.2.0.zip` sha256 `1d90604aa2dd7c140ab1bf283a901e47b32f03746a2595f75e9a5f0e2d7c9a48`,
`tools/verify.php` rc=0 vs angus pubkey; marketplace-repository manifest patched + `validate.php` PASS
+ pushed (`ab0e6b5`). Acceptance PASS end-to-end: a live vctrbase runtime's `RemoteRegistry` discovered
v1.2.0 (author Angus Fox) from the live marketplace, downloaded the artifact (digest match), and
`ArtifactSigning::verifyBytes` verified the signature against the trusted angus key. Newly-installed
instances are compatible (origin/master core `f7ad1f7` carries the Fabric + OAuth seams).

---

_Original ready-to-release handoff below (retained for the record)._

**Status at build time: READY-TO-RELEASE (halted).**

Branch `feat/integration-fabric-oauth-adoption` @ `d5dc575` (base `d36ec69` = `main`/`origin` @ v1.1.1).
Spec: `docs/superpowers/specs/2026-08-17-integration-fabric-oauth-adoption-design.md` ·
Plan: `docs/superpowers/plans/2026-08-17-integration-fabric-oauth-adoption.md` ·
Ledger: `.superpowers/sdd/progress.md`.

## What landed
- **Integration Fabric recording.** Each gbp sync (`syncLocations`/`syncReviews`/`syncPerformance`)
  now opens a core `IntegrationRun` alongside its existing `sync_runs` row — `gbp_locations_sync`
  (6h) / `gbp_reviews_sync` (1h) / `gbp_performance_sync` (24h), cadence armed on success **and**
  failure — so a silent/stale gbp integration is detectable by the host `integrations:health-sweep`.
  Service-level, so cron + manual-endpoint + OAuth-callback syncs are all recorded.
- **Full core-OAuth adoption.** A registered `GoogleOAuthProvider`; connect/callback/token-refresh
  routed through `App\Support\OAuth\OAuthConnectionManager`; a core `OAuthConnection` per grant holds
  the encrypted `secrets` (client_secret/access/refresh tokens); gbp `Connection` is now a thin domain
  record referencing the grant via `oauth_connection_id`. Token refresh is recorded as an
  `oauth_token_refresh` Fabric run by the core manager (free). Removed: `GoogleOAuthClient`, the
  `google_business_profile_oauth_states` table + `OauthState` model, and the three encrypted token
  columns (no data migration — no live users, per owner). Per-user callback check dropped (single-use,
  tenant-bound, time-boxed state is the capability — core's own posture).
- **Hygiene.** `GbpRelation::MIRRORS` → core `App\Support\EntityRelation::MIRRORS`. The StaffDirectory
  3-arg-mock item was a confirmed no-op (plugin never references StaffDirectory).

## Firewall proof
ZERO `vctrbase-php` core edits — `git -C ../../vctrbase-php status --porcelain` EMPTY, audited after
every one of the 6 tasks and at final review. No core path appears anywhere in the branch diff.

## Gate results (all green)
Pest **130 passed / 598 assertions** incl. `SignedInstallBootTest` + `SigningByteCompatTest` against
the signed v1.2.0 artifact · `npm run build` ok (`dist/entry.js` 97.21 kB) · vitest **6 passed**.
Baseline before work: 131 passing (drop reflects deleting `GbpOAuthClientTest` + 2 obviated cases,
offset by new connect/callback/fabric/provider tests).

## Review results
6/6 SDD tasks: fable-5 implementer + Opus-4.8 reviewer each. One Important fixed mid-flow (Task 4
migration `down()` `dropIndex` array→column-name form, rollback-safe). Final whole-branch Opus review:
**READY TO MERGE, 0 Critical / 0 Important.** 7 Minor findings, all triaged **deferrable** (see ledger
M2.1, M2.2, M5.1–M5.5) — notably M2.1 (wrap the whole sync body in one `runAsTenant` for symmetry) and
M5.2 (delete the orphan `connected` OAuthConnection when a callback aborts on missing refresh_token).

## Version bump proposed
**v1.2.0** (manifest + CHANGELOG already bumped on the branch).

## Release gates (both owner-held — do NOT bypass)
1. **Host deploy:** extracted gbp cannot call these seams until the host core (≥ the Integration
   Fabric + OAuth subsystem, i.e. `f7ad1f7`+, an rc4-class build) is DEPLOYED. Core is not yet
   prod-deployed.
2. **Touchpoint-5 batched release:** build-zip + angus-sign + publish to marketplace-repository.

## Residuals (NOT gbp work)
- **Host-ops:** core's `oauth:refresh-due` (proactive token refresh) and `integrations:health-sweep`
  (silence sweep) exist but are **not scheduled** in core (`routes/console.php`). Schedule them on the
  host for proactive refresh + monitoring to run. gbp's on-demand refresh records runs regardless.
- **Deferred core enhancement:** add `OAuthProvider::authorizeParams()` so Google's
  `access_type=offline&prompt=consent&include_granted_scopes` live in the provider instead of being
  appended by gbp's controller.
- **Deferred product items (unchanged):** NAP write-back, AI reply drafting, Cars-for-Sale feed,
  SLA-timer escalation of stale unreplied reviews, performance-history retention.
- **Env cleanup: DONE (2026-08-17).** The junk worktree copy `/home/carmelo/Work/VCTRS/vctrbase-php-gbp-test.broken-dda744c`
  (root-owned docker remnants) has been removed — cleared via a throwaway root container, then `rmdir`. The active
  test worktree `/home/carmelo/Work/VCTRS/vctrbase-php-gbp-test` remains intact on `f7ad1f7`.
