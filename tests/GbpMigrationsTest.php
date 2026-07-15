<?php

use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * These assertions run green only under the full plugin test harness (built in Task 6,
 * which provides gbp_bootstrap.php + gbpRunMigrations()). The migrations themselves are
 * verified now by `php -l` + a column-by-column diff against 01-schema.sql.
 */
const GBP_TABLES = [
    'google_business_profile_connections',
    'google_business_profile_locations',
    'google_business_profile_oauth_states',
    'google_business_profile_performance',
    'google_business_profile_reviews',
    'google_business_profile_sync_runs',
];

it('creates all six gbp tables with expected key columns', function () {
    gbpRunMigrations();

    foreach (GBP_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
        // Every tenant table carries the tenant discriminator + uuid PK the RLS policy needs.
        expect(Schema::hasColumns($table, ['id', 'tenant_type', 'tenant_id']))->toBeTrue();
    }

    // A couple of table-specific columns to prove the schema, not just the shape.
    expect(Schema::hasColumns('google_business_profile_connections', [
        'google_account_id', 'granted_scopes_json', 'access_token_encrypted',
        'refresh_token_encrypted', 'status', 'connected_by',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_locations', [
        'connection_id', 'google_location_id', 'title', 'selected_for_sync', 'profile_json',
    ]))->toBeTrue();
    expect(Schema::hasColumns('google_business_profile_oauth_states', [
        'user_id', 'state', 'code_verifier', 'redirect_uri', 'expires_at', 'consumed_at',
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
