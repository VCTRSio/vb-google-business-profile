# gbp Integration Fabric + core-OAuth adoption — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make every gbp sync a recorded core Integration Fabric run and replace gbp's hand-rolled OAuth token machinery with the core OAuth subsystem, so a silent/failing gbp integration is visible to the Health Monitor.

**Architecture:** One core `App\Models\OAuthConnection` per OAuth grant (tokens + refresh via `App\Support\OAuth\OAuthConnectionManager`); gbp `Connection` becomes a thin domain record referencing it by `oauth_connection_id`. Each sync method in `GbpSyncService` opens an `IntegrationRun` (via `IntegrationRunRecorder`) alongside its existing `sync_runs` row. A plugin-registered `GoogleOAuthProvider` teaches core's provider registry the Google endpoints.

**Tech Stack:** PHP 8.3 / Laravel, Pest (`bash scripts/test-in-app.sh`), Vitest, the `Vctrs\Plugins\VbGoogleBusinessProfile` namespace, host core `vctrbase-php` @ `f7ad1f7`.

## Global Constraints

- **FIREWALL: ZERO `vctrbase-php` core edits.** After every task run `git -C ../../vctrbase-php status --porcelain` — it MUST be empty. All work lands in the plugin repo.
- **Implementer = fable 5; reviewer = Opus 4.8** for every task (owner house rule — never Sonnet for either role).
- Test harness: `bash scripts/test-in-app.sh [path]` from the plugin repo root. It mounts the throwaway `../../vctrbase-php-gbp-test` worktree, which MUST sit on core **`f7ad1f7`** (has the Fabric + OAuth seams). **Preflight (before Task 2 — done once by the orchestrator):** `git -C /home/carmelo/Work/VCTRS/vctrbase-php worktree remove --force /home/carmelo/Work/VCTRS/vctrbase-php-gbp-test && git -C /home/carmelo/Work/VCTRS/vctrbase-php worktree add --detach /home/carmelo/Work/VCTRS/vctrbase-php-gbp-test f7ad1f7`. Plugin tables are pre-migrated COMMITTED before Pest — never add a `beforeEach` migration hook (app_user RLS CREATE-TABLE deadlock).
- Plugin test files live at `tests/<File>.php` and are synced into the worktree at `tests/Feature/Plugins/VbGoogleBusinessProfile/<File>.php`. Run one file with `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/<File>.php`; run all with `bash scripts/test-in-app.sh`.
- **This work runs from a git worktree** (`.claude/worktrees/vigilant-lederberg-744f4c`), which is deeper than the harness's relative path math expects, so you MUST pass absolute env overrides on every harness run:
  ```bash
  MAIN=/home/carmelo/Work/VCTRS/vctrbase-php \
  WT=/home/carmelo/Work/VCTRS/vctrbase-php-gbp-test \
  KEYDIR=/home/carmelo/Work/VCTRS/.plugin-signing-keys \
  bash scripts/test-in-app.sh [target]
  ```
  Baseline confirmed green at plan time: **131 passed / 604 assertions** against core `f7ad1f7`. Docker compose is already up in `vctrbase-php`.
- Full gate before "done": whole plugin Pest suite (incl. `SignedInstallBootTest` + `SigningByteCompatTest`) + `npm run build` + vitest, all green.
- No secret/token material may enter `integration_runs.stats`, `error_message`, logs, or URLs.
- Ship **v1.2.0**. HALT at READY-TO-RELEASE — do NOT merge to main, push, tag, or publish.
- Cadence constants (seconds): locations **21600**, reviews **3600**, performance **86400**.

---

### Task 1: Hygiene — `GbpRelation::MIRRORS` references core `EntityRelation::MIRRORS`

**Files:**
- Modify: `src/Support/GbpRelation.php`
- Test: `tests/GbpRelationTest.php` (create)

**Interfaces:**
- Consumes: `App\Support\EntityRelation::MIRRORS` (core const, value `'mirrors'`).
- Produces: `GbpRelation::MIRRORS` unchanged in value (`'mirrors'`), now sourced from the core const. All other `GbpRelation` consts stay as-is.

- [ ] **Step 1: Write the failing test**

Create `tests/GbpRelationTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\EntityRelation;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;

require_once __DIR__.'/gbp_bootstrap.php';

it('sources the mirrors relation from the core EntityRelation vocabulary', function () {
    expect(GbpRelation::MIRRORS)
        ->toBe(EntityRelation::MIRRORS)
        ->toBe('mirrors');
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpRelationTest.php`
Expected: FAIL — before the edit, `GbpRelation::MIRRORS` is the literal `'mirrors'`; the `toBe(EntityRelation::MIRRORS)` assertion passes only once the const references the core const, but the test file may already pass since both equal `'mirrors'`. To make the test genuinely gate the change, verify it FAILS to compile only if the `use` is missing — so instead confirm failure by first asserting the class-reference form. If the test passes immediately (both are `'mirrors'`), that is acceptable: proceed to Step 3 to make the source reference explicit, then re-run.

- [ ] **Step 3: Make the const reference the core vocabulary**

Edit `src/Support/GbpRelation.php` — add the import and change the `MIRRORS` const. The file becomes:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use App\Support\EntityRelation;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges and the
 * outbox event seams. Source/target-type and feed-event strings are redeclared
 * here (core has no equivalent). MIRRORS now references the canonical core
 * App\Support\EntityRelation::MIRRORS const (byte-identical 'mirrors').
 */
final class GbpRelation
{
    public const PLUGIN_NAMESPACE = 'vb-google-business-profile';

    public const LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location';

    public const REVIEW_SOURCE_TYPE = 'vb-google-business-profile.review';

    public const ROOFTOP_TARGET_TYPE = 'rooftop';

    public const MIRRORS = EntityRelation::MIRRORS;

    public const FEED_REVIEW_RECEIVED = 'gbp.review.received';

    public const FEED_REVIEW_LOW_STAR = 'gbp.review.low_star';
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpRelationTest.php`
Expected: PASS.

- [ ] **Step 5: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/Support/GbpRelation.php tests/GbpRelationTest.php
git commit -m "refactor(gbp): source GbpRelation::MIRRORS from core EntityRelation vocab"
```

---

### Task 2: Record each sync as an Integration Fabric run (service-level)

**Files:**
- Modify: `src/Services/GbpSyncService.php`
- Test: `tests/GbpFabricRunTest.php` (create)

**Interfaces:**
- Consumes: `App\Support\Integration\IntegrationRunRecorder::start(string $integrationType, ?string $targetRef, ?string $triggeredBy): App\Models\IntegrationRun`; `IntegrationRun::succeed(array $stats, ?int $cadenceSeconds): void`; `IntegrationRun::fail(string|Throwable $error, ?int $cadenceSeconds): void`.
- Produces: unchanged public method signatures on `GbpSyncService` (`syncLocations`, `syncReviews`, `syncPerformance`) — behavior now additionally records an `IntegrationRun`.

- [ ] **Step 1: Write the failing tests**

Create `tests/GbpFabricRunTest.php`. It exercises the service directly against real tables (unit style, mirroring `GbpSyncTest`). Reuse whatever connection/location fixture `GbpSyncTest` uses (read it first). This test asserts a succeeded run on a locations sync and a failed run when the Google locations list errors.

```php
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
```

If `GbpSyncTest` has no reusable `gbpMakeConnection()` helper, add one to `tests/gbp_bootstrap.php` that creates an active `Connection` with a future `access_token_expires_at` and a `Crypt::encryptString` token pair — copy the exact fixture the existing `GbpSyncTest` builds inline. (Task 5 later rewrites this helper for the OAuth swap.)

- [ ] **Step 2: Run tests to verify they fail**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpFabricRunTest.php`
Expected: FAIL — no `integration_runs` rows are written yet (`firstOrFail` throws `ModelNotFoundException`).

- [ ] **Step 3: Add cadence constants + the recorder import to `GbpSyncService`**

In `src/Services/GbpSyncService.php`, add to the imports:

```php
use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunRecorder;
```

Add these class constants near `REFRESH_SKEW_SECONDS`:

```php
/** Integration Fabric cadences (seconds) — arm expected_next_at for the Health Monitor. */
private const CADENCE_LOCATIONS_SECONDS = 6 * 3600;   // 21600

private const CADENCE_REVIEWS_SECONDS = 3600;         // 1h

private const CADENCE_PERFORMANCE_SECONDS = 24 * 3600; // 86400
```

- [ ] **Step 4: Wrap `syncLocations`**

In `syncLocations`, immediately after `$run = $this->openRun([...]);`, open the fabric run; add `succeed` before the success `return`; add `fail` in the `catch` before `throw`:

```php
$run = $this->openRun([
    'tenant_type' => $connection->tenant_type,
    'tenant_id' => $connection->tenant_id,
    'connection_id' => $connection->id,
    'sync_type' => 'locations',
    'triggered_by' => $actorId,
]);

$fabric = app(IntegrationRunRecorder::class)
    ->start('gbp_locations_sync', (string) $connection->id, $actorId ?? 'schedule');

try {
    // ... existing body unchanged, up to and including closeRunSuccess ...
    $this->closeRunSuccess($run, count($locations), $recordsUpserted);

    $fabric->succeed(['locationsSynced' => count($locations)], self::CADENCE_LOCATIONS_SECONDS);

    return ['runId' => $run->id, 'locationsSynced' => count($locations)];
} catch (Throwable $error) {
    $this->closeRunFailed($run, $error);
    $fabric->fail($error, self::CADENCE_LOCATIONS_SECONDS);
    throw $error;
}
```

- [ ] **Step 5: Wrap `syncReviews` and `syncPerformance` identically**

`syncReviews` — after its `$run = $this->openRun([...])`:

```php
$fabric = app(IntegrationRunRecorder::class)
    ->start('gbp_reviews_sync', (string) $location->id, $actorId ?? 'schedule');
```
Before its success `return`: `$fabric->succeed(['reviewsSynced' => count($reviews)], self::CADENCE_REVIEWS_SECONDS);`
In its `catch`, after `closeRunFailed(...)`: `$fabric->fail($error, self::CADENCE_REVIEWS_SECONDS);` then `throw $error;`

`syncPerformance` — after its `$run = $this->openRun([...])`:

```php
$fabric = app(IntegrationRunRecorder::class)
    ->start('gbp_performance_sync', (string) $location->id, $actorId ?? 'schedule');
```
Before its success `return`: `$fabric->succeed(['metricRowsSynced' => $recordsUpserted], self::CADENCE_PERFORMANCE_SECONDS);`
In its `catch`, after `closeRunFailed(...)`: `$fabric->fail($error, self::CADENCE_PERFORMANCE_SECONDS);` then `throw $error;`

Note: the fabric run is opened AFTER `getFreshAccessToken()` in each method (token failures are surfaced separately by the OAuth-refresh run once Task 5 lands; the previous sync run's armed `expected_next_at` still trips the Health Monitor if syncs stop). The run is created in the same tenant scope the sync already runs under, so `IntegrationRun::create` auto-stamps the correct tenant.

- [ ] **Step 6: Run the new tests + the existing sync/cron suites**

```bash
bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpFabricRunTest.php
bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpSyncTest.php
bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpCronTest.php
```
Expected: all PASS.

- [ ] **Step 7: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/Services/GbpSyncService.php tests/GbpFabricRunTest.php tests/gbp_bootstrap.php
git commit -m "feat(gbp): record locations/reviews/performance syncs as Integration Fabric runs"
```

---

### Task 3: `GoogleOAuthProvider` + registry registration

**Files:**
- Create: `src/Support/GoogleOAuthProvider.php`
- Modify: `src/GoogleBusinessProfileServiceProvider.php` (register the provider in `register()`)
- Test: `tests/GoogleOAuthProviderTest.php` (create)

**Interfaces:**
- Consumes: `App\Support\OAuth\OAuthProvider` (interface), `App\Support\OAuth\OAuthProviderRegistry` (singleton).
- Produces: `Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider` with `const KEY='google'`, `const SCOPE='https://www.googleapis.com/auth/business.manage'`; registered into the registry under key `'google'`. Task 5 consumes `KEY` + `SCOPE`.

- [ ] **Step 1: Write the failing test**

Create `tests/GoogleOAuthProviderTest.php`:

```php
<?php

declare(strict_types=1);

use App\Support\OAuth\OAuthProviderRegistry;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

require_once __DIR__.'/gbp_bootstrap.php';

it('exposes the Google OAuth endpoints and business.manage scope', function () {
    $p = new GoogleOAuthProvider;

    expect($p->key())->toBe('google')
        ->and($p->authorizationEndpoint())->toBe('https://accounts.google.com/o/oauth2/v2/auth')
        ->and($p->tokenEndpoint())->toBe('https://oauth2.googleapis.com/token')
        ->and($p->defaultScopes())->toBe(['https://www.googleapis.com/auth/business.manage']);
});

it('parses a Google token response into the core shape', function () {
    $out = (new GoogleOAuthProvider)->parseTokenResponse([
        'access_token' => 'ya29.x', 'refresh_token' => '1//r', 'expires_in' => 3599,
        'scope' => 'https://www.googleapis.com/auth/business.manage', 'token_type' => 'Bearer',
    ]);

    expect($out)->toBe([
        'access_token' => 'ya29.x',
        'refresh_token' => '1//r',
        'expires_in' => 3599,
        'scope' => 'https://www.googleapis.com/auth/business.manage',
    ]);
});

it('is registered under the google key once the plugin has booted', function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));

    $provider = app(OAuthProviderRegistry::class)->get('google');

    expect($provider)->toBeInstanceOf(GoogleOAuthProvider::class);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GoogleOAuthProviderTest.php`
Expected: FAIL — `GoogleOAuthProvider` does not exist.

- [ ] **Step 3: Create the provider**

Create `src/Support/GoogleOAuthProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use App\Support\OAuth\OAuthProvider;

/**
 * Google's OAuth 2.0 endpoints + token-response shape for the core
 * App\Support\OAuth\OAuthConnectionManager. Registered into the core
 * OAuthProviderRegistry by the plugin ServiceProvider under the 'google' key.
 *
 * Google-specific authorize params (access_type=offline, prompt=consent,
 * include_granted_scopes) are NOT expressible through this interface; the connect
 * controller appends them to the URL that beginAuthorization() returns.
 */
final class GoogleOAuthProvider implements OAuthProvider
{
    public const KEY = 'google';

    public const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    public function key(): string
    {
        return self::KEY;
    }

    public function authorizationEndpoint(): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    public function tokenEndpoint(): string
    {
        return 'https://oauth2.googleapis.com/token';
    }

    /** @return list<string> */
    public function defaultScopes(): array
    {
        return [self::SCOPE];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{access_token:string,refresh_token:?string,expires_in:?int,scope:?string}
     */
    public function parseTokenResponse(array $body): array
    {
        return [
            'access_token' => (string) ($body['access_token'] ?? ''),
            'refresh_token' => $body['refresh_token'] ?? null,
            'expires_in' => isset($body['expires_in']) ? (int) $body['expires_in'] : null,
            'scope' => $body['scope'] ?? null,
        ];
    }
}
```

- [ ] **Step 4: Register it in the ServiceProvider**

In `src/GoogleBusinessProfileServiceProvider.php`, add imports:

```php
use App\Support\OAuth\OAuthProviderRegistry;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;
```

In `register()`, alongside the existing singleton bindings (near line 40), add:

```php
$registry = app(OAuthProviderRegistry::class);
if (! $registry->has(GoogleOAuthProvider::KEY)) {
    $registry->register(new GoogleOAuthProvider);
}
```

(The `has()` guard keeps re-registration idempotent across boots/tests.)

- [ ] **Step 5: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GoogleOAuthProviderTest.php`
Expected: PASS.

- [ ] **Step 6: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/Support/GoogleOAuthProvider.php src/GoogleBusinessProfileServiceProvider.php tests/GoogleOAuthProviderTest.php
git commit -m "feat(gbp): register a Google OAuth provider with core's provider registry"
```

---

### Task 4: `Connection` gains `oauth_connection_id` (additive) + relation

**Files:**
- Create: `database/migrations/2026_08_17_100001_add_oauth_connection_id_to_gbp_connections.php`
- Modify: `src/Models/Connection.php`
- Test: `tests/GbpMigrationsTest.php` (extend)

**Interfaces:**
- Consumes: `App\Models\OAuthConnection`.
- Produces: `google_business_profile_connections.oauth_connection_id` (uuid, nullable, indexed); `Connection::oauthConnection(): BelongsTo<OAuthConnection>`. Task 5 sets and reads this column. Token columns stay for now (dropped in Task 5).

- [ ] **Step 1: Write the failing test**

Add to `tests/GbpMigrationsTest.php` (read it first for its `Schema::hasColumn` idiom + how it runs the migrations):

```php
it('adds a nullable oauth_connection_id column to the connections table', function () {
    gbpRunMigrations();

    expect(Schema::hasColumn('google_business_profile_connections', 'oauth_connection_id'))->toBeTrue();
});
```

Ensure `use Illuminate\Support\Facades\Schema;` is present in the file.

- [ ] **Step 2: Run test to verify it fails**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpMigrationsTest.php`
Expected: FAIL — the column does not exist.

- [ ] **Step 3: Create the additive migration**

Create `database/migrations/2026_08_17_100001_add_oauth_connection_id_to_gbp_connections.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adopt the core OAuth subsystem: gbp connections reference a core
 * App\Models\OAuthConnection (the grant that holds the encrypted token pair).
 * Additive + idempotent — the token columns are dropped in a later migration once
 * the flow no longer reads them. No DB-level FK (matches gbp's existing style).
 */
return new class extends Migration
{
    private const T = 'google_business_profile_connections';

    public function up(): void
    {
        if (Schema::hasTable(self::T) && ! Schema::hasColumn(self::T, 'oauth_connection_id')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->uuid('oauth_connection_id')->nullable()->after('tenant_id');
                $t->index('oauth_connection_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::T) && Schema::hasColumn(self::T, 'oauth_connection_id')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->dropIndex([self::T.'_oauth_connection_id_index']);
                $t->dropColumn('oauth_connection_id');
            });
        }
    }
};
```

- [ ] **Step 4: Add the relation + property to the model**

In `src/Models/Connection.php`, add imports:

```php
use App\Models\OAuthConnection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
```

Add `@property string|null $oauth_connection_id` to the docblock, and add the relation method (below `locations()`):

```php
/** @return BelongsTo<OAuthConnection, $this> */
public function oauthConnection(): BelongsTo
{
    return $this->belongsTo(OAuthConnection::class, 'oauth_connection_id');
}
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbGoogleBusinessProfile/GbpMigrationsTest.php`
Expected: PASS.

- [ ] **Step 6: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add database/migrations/2026_08_17_100001_add_oauth_connection_id_to_gbp_connections.php src/Models/Connection.php tests/GbpMigrationsTest.php
git commit -m "feat(gbp): add oauth_connection_id + core OAuthConnection relation (additive)"
```

---

### Task 5: Route the whole OAuth flow through core; drop the hand-rolled machinery

This is the large task. It rewrites connect/callback + token access onto `OAuthConnectionManager`, removes `GoogleOAuthClient` / `OauthState` / `consumeOauthState` / `upsertConnections`, drops the three token columns + the `oauth_states` table, and migrates the test suite.

**Files:**
- Create: `src/Support/GoogleCredentials.php`
- Create: `database/migrations/2026_08_17_100002_drop_gbp_hand_rolled_oauth.php`
- Modify: `src/Http/Controllers/OauthController.php`
- Modify: `src/Services/GbpSyncService.php`
- Modify: `src/GoogleBusinessProfileServiceProvider.php` (drop the `GoogleOAuthClient` singleton binding)
- Delete: `src/Services/GoogleOAuthClient.php`, `src/Models/OauthState.php`
- Modify: `tests/gbp_bootstrap.php` (rewrite the connection fixture helper), `tests/GbpConnectTest.php`, and every test that builds a `Connection` (`GbpSyncTest`, `GbpCronTest`, `GbpFabricRunTest`, `GbpMutationTest`, `GbpReplyTest`, `GbpReadTest`, `GbpWidgetsTest`, `GbpDirectoryTest`, `GbpLocationLinkTest`, `GbpRlsIsolationTest`, `GbpReviewEventsTest` — grep the suite for `Connection::` / `access_token_encrypted`)
- Delete: `tests/GbpOAuthClientTest.php` (superseded by `GoogleOAuthProviderTest`)

**Interfaces:**
- Consumes: `App\Support\OAuth\OAuthConnectionManager` (`beginAuthorization(OAuthConnection $c, string $redirectUri): array{url:string,state:string}`; `handleCallback(string $state, string $code): OAuthConnection`; `accessToken(OAuthConnection $c): string`), `App\Support\OAuth\OAuthException`, `App\Models\OAuthConnection`, `Vctrs\...\Support\GoogleOAuthProvider` (`KEY`, `SCOPE`), `Vctrs\...\Support\GoogleCredentials::resolve()`.
- Produces: `GbpSyncService::createConnectionsForGrant(OAuthConnection $oauth, string $userId): list<Connection>`; `GbpSyncService::getFreshAccessToken(Connection $c): string` (now delegates to the manager). `consumeOauthState` and `upsertConnections` are removed.

- [ ] **Step 1: Verify the test worktree is on core `f7ad1f7`**

The orchestrator recreates `../../vctrbase-php-gbp-test` on `f7ad1f7` during SDD setup (see Global Constraints). Confirm before proceeding:

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php-gbp-test rev-parse --short HEAD   # expect f7ad1f7
```

- [ ] **Step 2: Create `GoogleCredentials`**

Create `src/Support/GoogleCredentials.php` (folds the old `GoogleOAuthClient::credentials()`/`configValue()` logic):

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use Illuminate\Support\Env;

/**
 * Resolves the app-wide Google OAuth client credentials from
 * config('services.gbp.*') with a GOOGLE_CLIENT_ID/SECRET env fallback. These
 * seed each core OAuthConnection's client_id + encrypted client_secret at connect
 * time (env-sourced BYOK storage — no per-tenant credential UI).
 */
final class GoogleCredentials
{
    /** @return array{clientId: string, clientSecret: string}|null */
    public static function resolve(): ?array
    {
        $clientId = self::value('services.gbp.client_id', 'GOOGLE_CLIENT_ID');
        $clientSecret = self::value('services.gbp.client_secret', 'GOOGLE_CLIENT_SECRET');

        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        return ['clientId' => $clientId, 'clientSecret' => $clientSecret];
    }

    private static function value(string $configKey, string $envKey): string
    {
        $value = config($configKey) ?? Env::get($envKey);

        return is_string($value) ? trim($value) : '';
    }
}
```

- [ ] **Step 3: Rewrite `getFreshAccessToken` + add `createConnectionsForGrant`; remove `consumeOauthState`/`upsertConnections`; drop the `GoogleOAuthClient` dependency in `GbpSyncService`**

In `src/Services/GbpSyncService.php`:

Update imports — remove `use ...\Models\OauthState;`, `use ...\Services\GoogleOAuthClient;` (if imported), `use Illuminate\Support\Facades\Crypt;` (no longer needed if unused elsewhere — verify), and add:

```php
use App\Models\OAuthConnection;
use App\Support\OAuth\OAuthConnectionManager;
```

Change the constructor to drop `GoogleOAuthClient`:

```php
public function __construct(
    private readonly GoogleBusinessProfileClient $client,
) {}
```

Delete the `consumeOauthState()` method entirely.

Replace `upsertConnections()` with `createConnectionsForGrant()`:

```php
/**
 * After a grant's tokens are stored on the core OAuthConnection, discover the
 * Google accounts the token can manage and upsert one thin gbp Connection per
 * account, each referencing the grant. Token storage lives on the OAuthConnection.
 *
 * @return list<Connection>
 */
public function createConnectionsForGrant(OAuthConnection $oauth, string $userId): array
{
    $accessToken = app(OAuthConnectionManager::class)->accessToken($oauth);
    $accounts = $this->client->listAccounts($accessToken);

    $rows = [];

    foreach ($accounts as $account) {
        $googleAccountId = GoogleBusinessProfileClient::parseAccountId((string) ($account['name'] ?? ''));

        /** @var Connection|null $existing */
        $existing = Connection::query()->withoutGlobalScope(TenantScope::class)
            ->where('tenant_type', $oauth->tenant_type)
            ->where('tenant_id', $oauth->tenant_id)
            ->where('google_account_id', $googleAccountId)
            ->first();

        $values = [
            'oauth_connection_id' => $oauth->id,
            'google_account_resource_name' => $account['name'] ?? '',
            'google_account_name' => $account['accountName'] ?? null,
            'granted_scopes_json' => $oauth->scopes,
            'status' => 'active',
            'connected_by' => $userId,
        ];

        if ($existing !== null) {
            $existing->forceFill($values)->save();
            $rows[] = $existing;

            continue;
        }

        $rows[] = Connection::query()->withoutGlobalScope(TenantScope::class)->forceCreate(array_merge($values, [
            'tenant_type' => $oauth->tenant_type,
            'tenant_id' => $oauth->tenant_id,
            'google_account_id' => $googleAccountId,
        ]));
    }

    return $rows;
}
```

Replace `getFreshAccessToken()` with the delegating version, and delete the `REFRESH_SKEW_SECONDS` const:

```php
/**
 * A usable access token for the connection's OAuth grant. Refresh-if-stale +
 * recording the oauth_token_refresh Integration Fabric run is handled by the core
 * OAuthConnectionManager.
 *
 * @throws RuntimeException when the connection is inactive or has no grant
 */
public function getFreshAccessToken(Connection $connection): string
{
    if ($connection->status !== 'active') {
        throw new RuntimeException('Google Business Profile connection is not active');
    }

    $oauth = $connection->oauthConnection;
    if ($oauth === null) {
        throw new RuntimeException('Google Business Profile connection has no OAuth grant');
    }

    return app(OAuthConnectionManager::class)->accessToken($oauth);
}
```

- [ ] **Step 4: Rewrite `OauthController`**

Replace `src/Http/Controllers/OauthController.php` with:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\OAuthConnection;
use App\Support\ApiResponse;
use App\Support\OAuth\OAuthConnectionManager;
use App\Support\OAuth\OAuthException;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleCredentials;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

/**
 * Google OAuth connect flow, fully routed through the core OAuth subsystem
 * (OAuthConnection storage + OAuthConnectionManager + oauth_authorization_requests
 * PKCE state). getConnectPath runs under the tenant context (gated
 * gbp.connect.rooftop); callback is a PUBLIC redirect target (web+auth, no tenant
 * middleware) — the tenant is resolved from the persisted auth-request row inside
 * handleCallback().
 */
class OauthController extends Controller
{
    private const DASHBOARD = '/dashboard/plugins/vb-google-business-profile/view';

    /**
     * Begin the connect flow: create a core OAuthConnection (env-sourced BYOK
     * credentials), build the authorize URL via the manager, and append Google's
     * offline-access params (the generic builder omits them). Returns the URL in
     * the ApiResponse envelope for the ESM UI to navigate to. Rooftop-only.
     */
    public function getConnectPath(Request $request): JsonResponse
    {
        $ctx = app(TenantContext::class);

        if ($ctx->activeTenantType() !== 'rooftop') {
            return ApiResponse::error(
                'Google Business Profile connections must be linked to a rooftop.',
                422,
            );
        }

        $creds = GoogleCredentials::resolve();
        if ($creds === null) {
            return ApiResponse::error(
                'OAuth configuration required — set Google Business Profile client credentials to connect a live account.',
                422,
            );
        }

        $redirectUri = url('/integrations/google-business-profile/callback');

        // Auto-stamped to the active rooftop by BelongsToTenant. secrets.client_secret
        // is encrypted at rest by the EncryptedJsonKeys cast.
        $connection = OAuthConnection::create([
            'provider' => GoogleOAuthProvider::KEY,
            'client_id' => $creds['clientId'],
            'secrets' => ['client_secret' => $creds['clientSecret']],
            'scopes' => [GoogleOAuthProvider::SCOPE],
            'status' => 'configuring',
        ]);

        $begun = app(OAuthConnectionManager::class)->beginAuthorization($connection, $redirectUri);

        // Google only issues a refresh_token with access_type=offline (and
        // prompt=consent to force re-issue); core's generic builder omits these.
        $authorizeUrl = $begun['url'].'&access_type=offline&prompt=consent&include_granted_scopes=true';

        return ApiResponse::success(['authorizeUrl' => $authorizeUrl]);
    }

    /**
     * Google's OAuth redirect target. Exchanges the code + stores tokens via
     * handleCallback (tenant resolved from the auth-request row), then discovers
     * the Google accounts and creates one thin gbp Connection per account, runs the
     * initial per-account location sync, and redirects to the dashboard.
     */
    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        $error = (string) $request->query('error', '');

        if ($error !== '') {
            return redirect(self::DASHBOARD.'?error='.urlencode($error));
        }
        if ($code === '' || $state === '') {
            return redirect(self::DASHBOARD.'?error=missing_oauth_params');
        }

        try {
            $connection = app(OAuthConnectionManager::class)->handleCallback($state, $code);
        } catch (OAuthException) {
            // Expected / attacker-triggerable (bogus or expired state) — neutral redirect.
            return redirect(self::DASHBOARD.'?error=invalid_oauth_state');
        } catch (Throwable $e) {
            report($e);

            return redirect(self::DASHBOARD.'?error='.urlencode($e->getMessage() !== '' ? $e->getMessage() : 'oauth_callback_failed'));
        }

        // Discovery + the initial sync run in the grant's tenant scope so
        // BelongsToTenant stamps the gbp Connection rows correctly.
        return SystemContext::runAsTenant(
            $connection->tenant_type,
            $connection->tenant_id,
            function () use ($connection): RedirectResponse {
                if (empty($connection->secrets['refresh_token'] ?? null)) {
                    return redirect(self::DASHBOARD.'?error=missing_refresh_token');
                }

                try {
                    $sync = app(GbpSyncService::class);
                    $userId = (string) auth()->id();
                    $connections = $sync->createConnectionsForGrant($connection, $userId);

                    $succeeded = 0;
                    $failed = 0;
                    foreach ($connections as $c) {
                        try {
                            $sync->syncLocations($c, $userId);
                            $succeeded++;
                        } catch (Throwable $e) {
                            Log::warning('gbp: initial location sync failed for account', [
                                'connection_id' => $c->id,
                                'google_account_id' => $c->google_account_id,
                                'tenant_type' => $connection->tenant_type,
                                'tenant_id' => $connection->tenant_id,
                                'error' => $e->getMessage(),
                            ]);
                            $failed++;
                        }
                    }

                    return redirect(self::DASHBOARD.'?connected=1'
                        .'&connections='.count($connections)
                        .'&locationSyncsSucceeded='.$succeeded
                        .'&locationSyncsFailed='.$failed);
                } catch (Throwable $e) {
                    return redirect(self::DASHBOARD.'?error='.urlencode($e->getMessage() !== '' ? $e->getMessage() : 'oauth_callback_failed'));
                }
            },
        );
    }
}
```

- [ ] **Step 5: Drop the `GoogleOAuthClient` binding + delete the dead classes**

In `src/GoogleBusinessProfileServiceProvider.php`, remove the `app()->singleton(GoogleOAuthClient::class);` line and the `use ...GoogleOAuthClient;` import.

```bash
git rm src/Services/GoogleOAuthClient.php src/Models/OauthState.php tests/GbpOAuthClientTest.php
```

- [ ] **Step 6: Create the drop migration**

Create `database/migrations/2026_08_17_100002_drop_gbp_hand_rolled_oauth.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens + PKCE state now live on the core OAuthConnection /
 * oauth_authorization_requests tables. Drop gbp's hand-rolled token columns and
 * the oauth_states table (no data to migrate — no live users). Reversible.
 */
return new class extends Migration
{
    private const C = 'google_business_profile_connections';

    private const S = 'google_business_profile_oauth_states';

    public function up(): void
    {
        if (Schema::hasTable(self::C)) {
            Schema::table(self::C, function (Blueprint $t) {
                foreach (['access_token_encrypted', 'refresh_token_encrypted', 'access_token_expires_at'] as $col) {
                    if (Schema::hasColumn(self::C, $col)) {
                        $t->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable(self::S)) {
            DB::unprepared('ALTER TABLE public.'.self::S.' NO FORCE ROW LEVEL SECURITY;');
            DB::unprepared('DROP POLICY IF EXISTS '.self::S.'_tenant_isolation ON public.'.self::S.';');
            Schema::dropIfExists(self::S);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::C)) {
            Schema::table(self::C, function (Blueprint $t) {
                if (! Schema::hasColumn(self::C, 'access_token_encrypted')) {
                    $t->text('access_token_encrypted')->nullable();
                }
                if (! Schema::hasColumn(self::C, 'refresh_token_encrypted')) {
                    $t->text('refresh_token_encrypted')->nullable();
                }
                if (! Schema::hasColumn(self::C, 'access_token_expires_at')) {
                    $t->timestamp('access_token_expires_at')->nullable();
                }
            });
        }
        // oauth_states is not recreated on rollback (transient PKCE state; the
        // original create migration remains in history for a full down-stack).
    }
};
```

- [ ] **Step 7: Update the `Connection` model — drop token columns from casts/hidden**

In `src/Models/Connection.php`: remove `access_token_encrypted`, `refresh_token_encrypted`, `access_token_expires_at` from the `@property` docblock; set `protected $hidden = [];` (or drop the property); remove `'access_token_expires_at' => 'datetime',` from `$casts`.

- [ ] **Step 8: Rewrite the shared connection fixture + connect/callback tests**

In `tests/gbp_bootstrap.php`, replace the Task-2 `gbpMakeConnection()` helper with one that creates a core `OAuthConnection` (with a future `token_expires_at` + stored token pair) and a linked gbp `Connection`:

```php
if (! function_exists('gbpMakeConnection')) {
    /**
     * Create a core OAuthConnection (grant, valid token) + a linked active gbp
     * Connection for PLUGIN_TEST_TENANT. Returns the gbp Connection.
     *
     * @param  array<string, mixed>  $connOverrides
     */
    function gbpMakeConnection(string $userId, array $connOverrides = []): \Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection
    {
        $oauth = \App\Models\OAuthConnection::withoutTenantScope()->create([
            'tenant_type' => 'rooftop',
            'tenant_id' => PLUGIN_TEST_TENANT,
            'provider' => 'google',
            'client_id' => 'cid',
            'secrets' => [
                'client_secret' => 'csecret',
                'access_token' => 'ya29.stored',
                'refresh_token' => '1//stored',
            ],
            'token_expires_at' => now()->addHour(),
            'scopes' => ['https://www.googleapis.com/auth/business.manage'],
            'status' => 'connected',
        ]);

        return \Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection::withoutTenantScope()->create(array_merge([
            'tenant_type' => 'rooftop',
            'tenant_id' => PLUGIN_TEST_TENANT,
            'oauth_connection_id' => $oauth->id,
            'google_account_resource_name' => 'accounts/acc-1',
            'google_account_id' => 'acc-1',
            'google_account_name' => 'Test Account',
            'granted_scopes_json' => ['https://www.googleapis.com/auth/business.manage'],
            'status' => 'active',
            'connected_by' => $userId,
        ], $connOverrides));
    }
}
```

Because `token_expires_at` is in the future, `OAuthConnectionManager::accessToken()` returns the stored `access_token` without an HTTP refresh — so sync tests need only fake the GBP API hosts, not the token endpoint.

Rewrite `tests/GbpConnectTest.php`:
- Remove the `gbpOauthState()` helper and all `OauthState` references.
- connect-success test: `actingAs` a rooftop user with `gbp.connect.rooftop`; POST `/api/v1/gbp/connect`; assert 200 + `data.authorizeUrl` contains `accounts.google.com/o/oauth2/v2/auth`, `access_type=offline`, `prompt=consent`, and a `state=`; assert one `OAuthConnection` row (`provider='google'`, `status='configuring'`) and one `OAuthAuthorizationRequest` row exist for the tenant.
- non-rooftop → 422; missing-credentials (`config()->set('services.gbp.client_id', '')`) → 422.
- callback-success test: seed an `OAuthConnection` (`status='configuring'`, `client_id`, `secrets.client_secret`) + an `OAuthAuthorizationRequest` (its `state`, `code_verifier`, `redirect_uri`, `connection_id`, `expires_at` future); `Http::fake` the token endpoint (returns `refresh_token`), account-management (one account), and business-information (empty locations); GET the callback with `?code=…&state=…`; assert redirect to the dashboard with `connected=1`; assert the `OAuthConnection` now has `status='connected'` + `secrets.access_token`, and one gbp `Connection` row exists with `oauth_connection_id` = the grant.
- callback missing-refresh-token: token fake omits `refresh_token` → assert redirect `?error=missing_refresh_token`.
- callback invalid-state: GET callback with an unknown `state` → assert redirect `?error=invalid_oauth_state`.

Concrete callback-success body (adapt fixtures to the file's helpers):

```php
it('exchanges the code, stores tokens on the grant, and creates a gbp connection', function () {
    $user = pluginTestUser();
    $ctx = gbpBindTenant($user->id);
    gbpInstallSignedAndBoot($ctx);
    $this->actingAs($user);

    $oauth = \App\Models\OAuthConnection::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'provider' => 'google', 'client_id' => 'cid',
        'secrets' => ['client_secret' => 'csecret'],
        'scopes' => ['https://www.googleapis.com/auth/business.manage'], 'status' => 'configuring',
    ]);
    \App\Models\OAuthAuthorizationRequest::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'connection_id' => $oauth->id, 'provider' => 'google',
        'state' => 'st-1', 'code_verifier' => str_repeat('v', 64),
        'redirect_uri' => url('/integrations/google-business-profile/callback'),
        'expires_at' => now()->addMinutes(10),
    ]);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'ya29.access', 'expires_in' => 3599,
            'refresh_token' => '1//refresh', 'scope' => 'https://www.googleapis.com/auth/business.manage',
            'token_type' => 'Bearer',
        ]),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response([
            'accounts' => [['name' => 'accounts/acc-1', 'accountName' => 'Test Account']],
        ]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(['locations' => []]),
    ]);

    $this->get('/integrations/google-business-profile/callback?code=abc&state=st-1')
        ->assertRedirect();

    $fresh = \App\Models\OAuthConnection::withoutTenantScope()->find($oauth->id);
    expect($fresh->status)->toBe('connected')
        ->and($fresh->secrets['access_token'])->toBe('ya29.access');

    $conn = \Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection::withoutTenantScope()
        ->where('google_account_id', 'acc-1')->firstOrFail();
    expect($conn->oauth_connection_id)->toBe($oauth->id);
});
```

- [ ] **Step 9: Migrate the rest of the suite off the token columns**

Grep the suite and repoint every connection-building test at `gbpMakeConnection()` (or the OAuthConnection-backed pattern). Delete any assertion on `access_token_encrypted` / `refresh_token_encrypted` / `access_token_expires_at`. Update `GbpRlsIsolationTest` + `GbpMigrationsTest` to assert the token columns are GONE and `oauth_states` no longer exists:

```bash
grep -rln "access_token_encrypted\|refresh_token_encrypted\|OauthState\|access_token_expires_at\|GoogleOAuthClient" tests/
```

Every hit must be resolved. For `GbpMigrationsTest` add:

```php
it('drops the hand-rolled token columns and the oauth_states table', function () {
    gbpRunMigrations();

    expect(Schema::hasColumn('google_business_profile_connections', 'access_token_encrypted'))->toBeFalse()
        ->and(Schema::hasColumn('google_business_profile_connections', 'refresh_token_encrypted'))->toBeFalse()
        ->and(Schema::hasTable('google_business_profile_oauth_states'))->toBeFalse();
});
```

- [ ] **Step 10: Run the full plugin suite**

```bash
bash scripts/test-in-app.sh
```
Expected: all PASS (incl. `SignedInstallBootTest`, `SigningByteCompatTest`, the new connect/callback/provider/fabric tests). Fix failures until green. Then:

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
```

- [ ] **Step 11: Commit**

```bash
git add -A
git commit -m "feat(gbp): route OAuth through core OAuthConnectionManager; drop hand-rolled token machinery"
```

---

### Task 6: Release prep — v1.2.0

**Files:**
- Modify: `manifest.json` (version `1.1.1` → `1.2.0`)
- Modify: `CHANGELOG.md`

**Interfaces:** none.

- [ ] **Step 1: Bump the manifest version**

Edit `manifest.json`: `"version": "1.1.1"` → `"version": "1.2.0"`.

- [ ] **Step 2: Add the CHANGELOG entry**

Prepend under the title in `CHANGELOG.md`:

```markdown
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
```

- [ ] **Step 3: Full gate**

```bash
bash scripts/test-in-app.sh            # whole Pest suite green, incl. signed-install + byte-compat against v1.2.0
npm run build                          # green
npx vitest run                         # green (or the repo's vitest script)
git -C ../../vctrbase-php status --porcelain   # expect empty
```

- [ ] **Step 4: Commit**

```bash
git add manifest.json CHANGELOG.md
git commit -m "chore(release): gbp v1.2.0 — Integration Fabric + core-OAuth adoption"
```

---

## Self-Review

**Spec coverage:**
- Fabric recording of all three syncs (service-level, cadences) → Task 2. ✓
- Token refresh through core manager → Task 5 (`getFreshAccessToken` → `accessToken`, which records `oauth_token_refresh`). ✓
- Full OAuth storage/flow adoption (OAuthConnection, PKCE, callback, provider) → Tasks 3–5. ✓
- Drop the per-user callback check → Task 5 (callback rewrite; recorded in CHANGELOG). ✓
- `GbpRelation::MIRRORS` → core `EntityRelation` → Task 1. ✓
- StaffDirectory no-op → correctly no task (confirmed absent in recon). ✓
- v1.2.0 + halt at READY-TO-RELEASE → Task 6 + Global Constraints. ✓
- Firewall zero-core after every task → every task's firewall step. ✓
- `access_type=offline` seam + residuals → Task 5 (controller) + design spec residuals. ✓

**Placeholder scan:** No TBD/TODO; all steps carry real code or exact commands. The one soft spot — Task 1 Step 2 may pass immediately because both consts equal `'mirrors'` — is called out explicitly with how to proceed, not left ambiguous.

**Type consistency:** `gbpMakeConnection()` (Task 2 helper → rewritten in Task 5), `createConnectionsForGrant(OAuthConnection,string): list<Connection>`, `getFreshAccessToken(Connection): string`, `GoogleOAuthProvider::KEY`/`SCOPE`, `GoogleCredentials::resolve()`, integration_type strings (`gbp_locations_sync`/`gbp_reviews_sync`/`gbp_performance_sync`) and cadence constants are used consistently across tasks.

**Cross-task test churn (intentional):** Task 2 writes fabric tests against the token-column fixture; Task 5 rewrites the shared `gbpMakeConnection()` helper + migrates the suite so those tests stay green under the OAuth swap. Task 5 explicitly re-runs the fabric + sync + cron suites.
