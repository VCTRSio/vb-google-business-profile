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
