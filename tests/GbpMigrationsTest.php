<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * These assertions run green only under the full plugin test harness (built in Task 6,
 * which provides gbp_bootstrap.php + gbpRunMigrations()). The migrations themselves are
 * verified now by `php -l` + a column-by-column diff against 01-schema.sql.
 */
const GBP_TABLES = [
    'google_business_profile_connections',
    'google_business_profile_locations',
    'google_business_profile_performance',
    'google_business_profile_reviews',
    'google_business_profile_sync_runs',
];

it('creates the five gbp tables with expected key columns', function () {
    gbpRunMigrations();

    foreach (GBP_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
        // Every tenant table carries the tenant discriminator + uuid PK the RLS policy needs.
        expect(Schema::hasColumns($table, ['id', 'tenant_type', 'tenant_id']))->toBeTrue();
    }

    // A couple of table-specific columns to prove the schema, not just the shape.
    expect(Schema::hasColumns('google_business_profile_connections', [
        'google_account_id', 'granted_scopes_json', 'status', 'connected_by',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_locations', [
        'connection_id', 'google_location_id', 'title', 'selected_for_sync', 'profile_json',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_performance', [
        'location_id', 'metric_key', 'bucket_start', 'metric_value', 'raw_json',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_reviews', [
        'location_id', 'google_review_id', 'star_rating', 'comment', 'raw_json',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_sync_runs', [
        'sync_type', 'status', 'records_fetched', 'records_upserted', 'error_details_json',
    ]))->toBeTrue();
});

it('adds a nullable oauth_connection_id column to the connections table', function () {
    gbpRunMigrations();

    expect(Schema::hasColumn('google_business_profile_connections', 'oauth_connection_id'))->toBeTrue();
});

it('drops the hand-rolled token columns and the oauth_states table', function () {
    gbpRunMigrations();

    expect(Schema::hasColumn('google_business_profile_connections', 'access_token_encrypted'))->toBeFalse()
        ->and(Schema::hasColumn('google_business_profile_connections', 'refresh_token_encrypted'))->toBeFalse()
        ->and(Schema::hasColumn('google_business_profile_connections', 'access_token_expires_at'))->toBeFalse()
        ->and(Schema::hasTable('google_business_profile_oauth_states'))->toBeFalse();
});

it('creates the unique (tenant_id, google_review_id) index on the reviews table', function () {
    gbpRunMigrations();

    $idx = DB::selectOne(
        "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = ? AND indexname = ?",
        ['google_business_profile_reviews', 'google_business_profile_reviews_tenant_review_unique'],
    );

    expect($idx)->not->toBeNull();
    expect($idx->indexdef)->toContain('UNIQUE');
    expect($idx->indexdef)->toContain('tenant_id');
    expect($idx->indexdef)->toContain('google_review_id');
});

it('rejects a duplicate (tenant_id, google_review_id) review at the database level', function () {
    gbpRunMigrations();

    // Runs on the default superuser connection (RLS bypassed), so the ONLY thing that
    // can reject the second insert is the unique index. The duplicate insert is wrapped
    // in a nested transaction (savepoint) so the violation rolls back to the savepoint
    // instead of poisoning the surrounding DatabaseTransactions transaction.
    $tenantId = (string) Str::uuid();
    $locationId = (string) Str::uuid();

    $insert = fn () => DB::table('google_business_profile_reviews')->insert([
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => $tenantId,
        'location_id' => $locationId,
        'google_review_resource_name' => 'accounts/a/locations/l/reviews/dup',
        'google_review_id' => 'dup-review-1',
        'star_rating' => 5,
        'raw_json' => '{}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $insert();

    expect(fn () => DB::transaction($insert))
        ->toThrow(UniqueConstraintViolationException::class);

    // Clean up the seeded row (default connection is not wrapped for this raw table? —
    // DatabaseTransactions rolls back the outer transaction, but delete defensively).
    DB::table('google_business_profile_reviews')->where('tenant_id', $tenantId)->delete();
});

it('applies the fail-closed tenant_isolation policy + FORCE on every gbp table', function () {
    gbpRunMigrations();

    foreach (GBP_TABLES as $t) {
        $pol = \DB::selectOne('SELECT polname FROM pg_policy WHERE polrelid = ?::regclass', ["public.{$t}"]);
        expect($pol?->polname)->toBe("{$t}_tenant_isolation");

        $forced = \DB::selectOne('SELECT relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ["public.{$t}"]);
        expect($forced?->relforcerowsecurity)->toBeTrue();

        // Cross-check the policy is visible via pg_policies (name + table) too.
        $row = \DB::selectOne(
            'SELECT policyname FROM pg_policies WHERE schemaname = ? AND tablename = ?',
            ['public', $t],
        );
        expect($row?->policyname)->toBe("{$t}_tenant_isolation");
    }
});
