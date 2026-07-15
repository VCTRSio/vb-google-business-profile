<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * google_business_profile_reviews — matches docker/postgres/init/01-schema.sql
 * column-for-column (CREATE TABLE 1292–1311; PK 3396–3397).
 *
 * Sanctioned divergences: see the connections migration docblock. star_rating is
 * `integer NOT NULL` → ->integer(). Fail-closed tenant RLS reproduced verbatim from core's
 * enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'google_business_profile_reviews';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('location_id');
                $t->text('google_review_resource_name');
                $t->text('google_review_id');
                $t->text('reviewer_display_name')->nullable();
                $t->text('reviewer_profile_photo_url')->nullable();
                $t->integer('star_rating');
                $t->text('comment')->nullable();
                $t->timestamp('review_created_at')->nullable();
                $t->timestamp('review_updated_at')->nullable();
                $t->text('reply_comment')->nullable();
                $t->timestamp('reply_updated_at')->nullable();
                $t->jsonb('raw_json')->default(DB::raw("'{}'::jsonb"));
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
