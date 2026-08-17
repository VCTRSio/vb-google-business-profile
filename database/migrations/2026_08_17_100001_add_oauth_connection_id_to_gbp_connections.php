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
