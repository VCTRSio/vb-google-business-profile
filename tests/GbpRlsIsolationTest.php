<?php

declare(strict_types=1);

/**
 * Cross-tenant isolation proof on the plugin's OWN tables, enforced by Postgres
 * FORCE ROW LEVEL SECURITY as the non-superuser app_user (pgsql_app) — NOT by the
 * Eloquent tenant scope. Obligation (b)(1) of the gbp extraction spec: cross-tenant
 * RLS isolation under app_user on the installed tables, BOTH directions.
 *
 * Mirrors vb-hrizn HriznRlsIsolationTest. The gbp tables already exist in the restored
 * schema, but WITHOUT the plugin's fail-closed policy/FORCE/app_user grant (those are
 * applied by the plugin's own migrations, reproducing core's enforce_real_rls). So the
 * DDL/seed run on `pgsql_ddl` — a clone of the pgsql (superuser) config that
 * DatabaseTransactions never wraps, hence autocommits:
 *   - gbpRunMigrations() applies the policy + FORCE + app_user grant (idempotent:
 *     hasTable guards the CREATE, applyRls() runs unconditionally) on a COMMITTED
 *     connection, so the separate app_user session sees them;
 *   - the superuser bypasses RLS, so it seeds both tenants directly;
 *   - a committed bypass-sanity count of 2 first proves both rows genuinely exist and
 *     WOULD be returned if RLS were not enforcing — so isolation cannot pass trivially.
 *
 * The reads strip TenantScope (withoutGlobalScope) so the ONLY thing that can hide the
 * other tenant's row is the database policy keyed off the app.tenant_* GUCs.
 */

use App\Support\Rls\TenantGuc;
use App\Support\Scopes\TenantScope;
use App\Support\SystemContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

require_once __DIR__.'/gbp_bootstrap.php';

afterEach(fn () => TenantGuc::clear());

it('enforces cross-tenant isolation on gbp connections/locations/reviews under app_user FORCE RLS (both directions)', function () {
    // A committed, unwrapped owner (superuser) connection for the plugin RLS + seed.
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');

    $a = (string) Str::uuid();
    $b = (string) Str::uuid();
    $priorDefault = config('database.default');

    // Seed one connection + one location + one review per tenant, committed (superuser
    // bypasses RLS) so the separate app_user session can see them.
    $seed = function (string $tid) {
        $connId = (string) Str::uuid();
        $locId = (string) Str::uuid();
        $revId = (string) Str::uuid();

        DB::connection('pgsql_ddl')->table('google_business_profile_connections')->insert([
            'id' => $connId,
            'tenant_type' => 'rooftop',
            'tenant_id' => $tid,
            'google_account_resource_name' => 'accounts/'.substr($tid, 0, 8),
            'google_account_id' => 'acc-'.substr($tid, 0, 8),
            'google_account_name' => 'Acct',
            'granted_scopes_json' => '[]',
            'access_token_encrypted' => Crypt::encryptString('x'),
            'refresh_token_encrypted' => Crypt::encryptString('y'),
            'status' => 'active',
            'connected_by' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('pgsql_ddl')->table('google_business_profile_locations')->insert([
            'id' => $locId,
            'tenant_type' => 'rooftop',
            'tenant_id' => $tid,
            'connection_id' => $connId,
            'google_location_resource_name' => 'locations/'.substr($locId, 0, 8),
            'google_location_id' => 'loc-'.substr($locId, 0, 8),
            'title' => 'Rooftop',
            'selected_for_sync' => true,
            'profile_json' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('pgsql_ddl')->table('google_business_profile_reviews')->insert([
            'id' => $revId,
            'tenant_type' => 'rooftop',
            'tenant_id' => $tid,
            'location_id' => $locId,
            'google_review_resource_name' => 'reviews/'.substr($revId, 0, 8),
            'google_review_id' => 'rev-'.substr($revId, 0, 8),
            'star_rating' => 5,
            'review_created_at' => now(),
            'raw_json' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    try {
        // Apply the fail-closed policy + FORCE + app_user grant on the committed clone.
        config(['database.default' => 'pgsql_ddl']);
        DB::purge('pgsql_ddl');
        gbpRunMigrations();

        $seed($a);
        $seed($b);

        // Sanity / anti-false-pass: both tenants' rows are genuinely committed and would
        // be returned absent RLS (superuser owner bypasses the policy).
        foreach (['google_business_profile_connections', 'google_business_profile_locations', 'google_business_profile_reviews'] as $t) {
            $committed = DB::connection('pgsql_ddl')->table($t)->whereIn('tenant_id', [$a, $b])->count();
            expect($committed)->toBe(2, "expected 2 committed rows in {$t}");
        }

        // Switch to the real runtime posture: non-superuser app_user, FORCE RLS.
        config(['database.default' => 'pgsql_app']);
        DB::purge('pgsql_app');

        // Direction A→ : as tenant A, only A's rows are visible; B is invisible.
        SystemContext::runAsTenant('rooftop', $a, function () use ($a, $b) {
            expect(Connection::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$a]);
            expect(Location::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$a]);
            expect(Review::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$a]);
        });

        // Direction B→ : as tenant B, only B's rows are visible; A is invisible.
        SystemContext::runAsTenant('rooftop', $b, function () use ($a, $b) {
            expect(Connection::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$b]);
            expect(Location::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$b]);
            expect(Review::on('pgsql_app')->withoutGlobalScope(TenantScope::class)
                ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all())->toBe([$b]);
        });
    } finally {
        TenantGuc::clear();
        // Shared pre-existing tables — delete only the seeded rows (do NOT drop). FORCE
        // RLS / the grant stay applied (idempotent; the superuser owner bypasses FORCE).
        foreach (['google_business_profile_reviews', 'google_business_profile_locations', 'google_business_profile_connections'] as $t) {
            DB::connection('pgsql_ddl')->table($t)->whereIn('tenant_id', [$a, $b])->delete();
        }
        config(['database.default' => $priorDefault]);
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});
