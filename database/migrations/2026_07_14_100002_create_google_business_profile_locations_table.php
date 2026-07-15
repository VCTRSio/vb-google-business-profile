<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * google_business_profile_locations — matches docker/postgres/init/01-schema.sql
 * column-for-column (CREATE TABLE 1227–1245; PK 3372–3373).
 *
 * Sanctioned divergences: see the connections migration docblock (enum→string, uuid PK
 * default, jsonb ::jsonb default, ->timestamps() nullable Eloquent-supplied). Fail-closed
 * tenant RLS reproduced verbatim from core's enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'google_business_profile_locations';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('connection_id');
                $t->text('google_location_resource_name');
                $t->text('google_location_id');
                $t->text('title');
                $t->text('store_code')->nullable();
                $t->text('phone_number')->nullable();
                $t->text('website_url')->nullable();
                $t->text('primary_category')->nullable();
                $t->text('open_info_status')->nullable();
                $t->boolean('selected_for_sync')->default(false);
                $t->jsonb('profile_json')->default(DB::raw("'{}'::jsonb"));
                $t->timestamp('last_synced_at')->nullable();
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
