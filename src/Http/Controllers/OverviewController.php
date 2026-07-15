<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;

class OverviewController extends Controller
{
    public function index(): Response
    {
        $reviewCount = Review::query()->count();
        $averageRating = $reviewCount > 0
            ? round((float) Review::query()->avg('star_rating'), 1)
            : null;

        $performanceTotals = PerformanceMetric::query()
            ->selectRaw('metric_key, sum(metric_value) as total')
            ->where('bucket_start', '>=', now()->subDays(30))
            ->groupBy('metric_key')
            ->orderBy('metric_key')
            ->get()
            ->map(fn ($row) => [
                'metricKey' => $row->metric_key,
                'total' => (float) $row->total,
            ]);

        return Inertia::render('GoogleBusinessProfile/Index', [
            'connections' => Connection::query()->latest('created_at')->get(),
            'locations' => Location::query()->orderBy('title')->get(),
            'reviews' => Review::query()
                ->orderByDesc('review_created_at')
                ->limit(10)
                ->get(),
            'syncRuns' => SyncRun::query()->latest('created_at')->limit(10)->get(),
            'performanceTotals' => $performanceTotals,
            'stats' => [
                'connections' => Connection::query()->count(),
                'locations' => Location::query()->count(),
                'reviews' => $reviewCount,
                'averageRating' => $averageRating,
            ],
        ]);
    }
}
