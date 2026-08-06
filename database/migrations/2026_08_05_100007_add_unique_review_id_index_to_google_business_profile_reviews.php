<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add a UNIQUE index on (tenant_id, google_review_id) to
 * google_business_profile_reviews.
 *
 * Without it, a concurrent cron + manual sync of the same location can both read
 * `$existing === null` in GbpSyncService::syncReviews, both INSERT the same Google
 * review (duplicate row) and both fire its reputation events (double
 * FeedEventRequested / TaskRequested). This DB constraint makes the losing INSERT a
 * no-op (caught + re-selected by the service's atomic firstOrCreate), so the review
 * is stored exactly once and its events fire exactly once.
 *
 * Additive + idempotent (CREATE UNIQUE INDEX IF NOT EXISTS) so the harness's
 * committed pre-migrate can re-run it safely. RLS-neutral: adding an index needs no
 * policy/FORCE/grant change — the table's existing fail-closed tenant RLS is left
 * exactly as its create migration set it.
 */
return new class extends Migration
{
    private const T = 'google_business_profile_reviews';

    private const IDX = 'google_business_profile_reviews_tenant_review_unique';

    public function up(): void
    {
        $t = self::T;
        $idx = self::IDX;
        DB::unprepared("CREATE UNIQUE INDEX IF NOT EXISTS {$idx} ON public.{$t} (tenant_id, google_review_id);");
    }

    public function down(): void
    {
        $idx = self::IDX;
        DB::unprepared("DROP INDEX IF EXISTS public.{$idx};");
    }
};
