<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * google_business_profile_connections — matches docker/postgres/init/01-schema.sql
 * column-for-column (CREATE TABLE 1202–1220; PK 3364–3365).
 *
 * Sanctioned divergences (identical rationale to the vb-hrizn extraction template):
 *   - tenant_type native pg enum → string. The RLS predicate casts (tenant_type)::text,
 *     so it is enum/string agnostic.
 *   - UUID PK via ->default(gen_random_uuid()) (schema: id uuid DEFAULT gen_random_uuid()).
 *   - jsonb columns via ->jsonb() with a raw ::jsonb default to match the schema default.
 *   - created_at/updated_at declared via ->timestamps() (nullable, Eloquent-supplied) vs
 *     the schema's NOT NULL DEFAULT now() — Eloquent always stamps both on write.
 *
 * Fail-closed tenant RLS is reproduced verbatim from core's enforce_real_rls: a clean
 * external install is never swept by that core migration, so skipping RLS would leave the
 * table with no isolation (silent cross-tenant leak on any post-#6 host).
 */
return new class extends Migration
{
    private const T = 'google_business_profile_connections';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->text('google_account_resource_name');
                $t->text('google_account_id');
                $t->text('google_account_name')->nullable();
                $t->jsonb('granted_scopes_json')->default(DB::raw("'[]'::jsonb"));
                $t->text('access_token_encrypted');
                $t->text('refresh_token_encrypted');
                $t->timestamp('access_token_expires_at')->nullable();
                $t->text('status')->default('active');
                $t->uuid('connected_by');
                $t->timestamp('last_locations_synced_at')->nullable();
                $t->timestamp('last_reviews_synced_at')->nullable();
                $t->timestamp('last_reporting_synced_at')->nullable();
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent
            });
        }
        $this->applyRls();
    }

    private function applyRls(): void
    {
        $t = self::T;
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
