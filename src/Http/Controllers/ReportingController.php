<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;

/**
 * Session-authed /api/v1/gbp/reporting read endpoint. Ports core router.ts
 * getReportingOverview (router.ts:252): summarises a location's performance
 * metrics over the last N days (1..365, default 30). Verifies the location
 * belongs to the tenant (findOrFail under scope → 404), sums metric_value per
 * (metric_key, dimension_key, dimension_value, bucket_start), then folds the
 * grouped rows into a totals map (non-keyword rows summed by metric_key) plus a
 * top-20 search_keyword impressions list sorted desc (router.ts:308-334). Gated
 * gbp.reporting.read.rooftop by the route middleware.
 */
class ReportingController extends Controller
{
    /**
     * GET /api/v1/gbp/reporting?locationId&days
     */
    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'locationId' => 'required|uuid',
            'days' => 'sometimes|integer|min:1|max:365',
        ]);

        $days = (int) ($validated['days'] ?? 30);

        // Verify the location belongs to this tenant (auto-scoped) → 404 otherwise.
        Location::query()->findOrFail($validated['locationId']);

        $rows = PerformanceMetric::query()
            ->selectRaw('metric_key, dimension_key, dimension_value, bucket_start, sum(metric_value) as total')
            ->where('location_id', $validated['locationId'])
            ->where('bucket_start', '>=', now()->subDays($days))
            ->groupBy('metric_key', 'dimension_key', 'dimension_value', 'bucket_start')
            ->get();

        /** @var array<string, float> $totals */
        $totals = [];
        /** @var list<array{keyword: string, bucketStart: string, impressions: float}> $topKeywords */
        $topKeywords = [];

        foreach ($rows as $row) {
            // `total` is a selectRaw aggregate alias, not a declared model column,
            // so read it through getAttribute() to stay phpstan-clean.
            $val = (float) $row->getAttribute('total');

            if ($row->dimension_key === 'search_keyword' && $row->dimension_value !== null && $row->dimension_value !== '') {
                $topKeywords[] = [
                    'keyword' => (string) $row->dimension_value,
                    'bucketStart' => $row->bucket_start->toIso8601String(),
                    'impressions' => $val,
                ];
            } else {
                $totals[$row->metric_key] = ($totals[$row->metric_key] ?? 0.0) + $val;
            }
        }

        usort($topKeywords, fn (array $a, array $b): int => $b['impressions'] <=> $a['impressions']);

        return ApiResponse::success([
            'totals' => $totals,
            'topKeywords' => array_slice($topKeywords, 0, 20),
        ]);
    }
}
