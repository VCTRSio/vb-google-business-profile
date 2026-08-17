<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile;

use App\Plugins\Contracts\PluginModule;
use App\Plugins\Contracts\ProvidesScheduledTasks;
use App\Plugins\PluginManifest;
use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\OAuth\OAuthProviderRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\LocationsSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\PerformanceSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Jobs\ReviewsSyncJob;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleBusinessProfileClient;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleOAuthClient;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

class GoogleBusinessProfileServiceProvider implements PluginModule, ProvidesScheduledTasks
{
    /** Sentiment-graded palette for review-rating donut slices (widgets.ts:49-54). */
    private const RATING_RED = '#ef4444';   // 1–2★

    private const RATING_ORANGE = '#f97316'; // 3★

    private const RATING_GREEN = '#22c55e';  // 4–5★

    public function __construct(private readonly PluginManifest $manifest, private readonly string $dir) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');

        app()->singleton(GoogleOAuthClient::class);
        app()->singleton(GoogleBusinessProfileClient::class);
        app()->singleton(GbpSyncService::class);
        app()->singleton(GbpDirectory::class);

        $registry = app(OAuthProviderRegistry::class);
        if (! $registry->has(GoogleOAuthProvider::KEY)) {
            $registry->register(new GoogleOAuthProvider);
        }
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    /**
     * The four dashboard widgets — ports widgets.ts: connectedLocations,
     * unrepliedReviews, reviewSentiment, recentReviews. Each entry is
     * [requiredPermission, resolver] and the resolver returns the platform's
     * ['type' => …, 'payload' => …] envelope. All resolvers read through the
     * tenant-scoped models, so they are auto-scoped to the request tenant.
     *
     * @return array<string, array{0: string, 1: \Closure}>
     */
    public function widgets(): array
    {
        return [
            // widgets.ts connectedLocations: locations linked to a connection.
            'connectedLocations' => [
                'gbp.locations.read.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Connected locations',
                        'value' => Location::query()->whereNotNull('connection_id')->count(),
                    ],
                ],
            ],
            // widgets.ts unrepliedReviews: reviews with a null reply_comment.
            'unrepliedReviews' => [
                'gbp.reviews.read.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Unreplied reviews',
                        'value' => Review::query()->whereNull('reply_comment')->count(),
                    ],
                ],
            ],
            // widgets.ts reviewSentiment: last-90d reviews grouped by star_rating.
            'reviewSentiment' => [
                'gbp.reviews.read.rooftop',
                fn () => [
                    'type' => 'chart',
                    'payload' => [
                        'label' => 'Review sentiment (90d)',
                        'data' => $this->reviewSentimentSlices(),
                    ],
                ],
            ],
            // widgets.ts recentReviews: 5 most recent by review_created_at.
            'recentReviews' => [
                'gbp.reviews.read.rooftop',
                fn () => [
                    'type' => 'list',
                    'payload' => [
                        'label' => 'Recent reviews',
                        'items' => $this->recentReviewRows(),
                    ],
                ],
            ],
        ];
    }

    /**
     * Last-90-day reviews grouped by star rating 1..5, always emitting all five
     * slices (zero-filled) with sentiment colours (widgets.ts:110-144).
     *
     * @return list<array{label: string, value: int, color: string}>
     */
    private function reviewSentimentSlices(): array
    {
        $ninetyDaysAgo = Carbon::now('UTC')->subDays(90);

        $byRating = Review::query()
            ->where('review_created_at', '>=', $ninetyDaysAgo)
            ->selectRaw('star_rating as rating, count(*) as value')
            ->groupBy('star_rating')
            ->toBase()
            ->get()
            ->reduce(function (array $carry, object $row): array {
                $rating = (int) $row->rating;
                if ($rating >= 1 && $rating <= 5) {
                    $carry[$rating] = (int) $row->value;
                }

                return $carry;
            }, []);

        $slices = [];
        foreach ([1, 2, 3, 4, 5] as $rating) {
            $slices[] = [
                'label' => $rating.'★',
                'value' => $byRating[$rating] ?? 0,
                'color' => $this->ratingColor($rating),
            ];
        }

        return $slices;
    }

    /** Colour for a review-rating slice (widgets.ts:49-54). */
    private function ratingColor(int $rating): string
    {
        if ($rating <= 2) {
            return self::RATING_RED;
        }
        if ($rating === 3) {
            return self::RATING_ORANGE;
        }

        return self::RATING_GREEN;
    }

    /**
     * Five most recent reviews by review_created_at, formatted like
     * widgets.ts:150-179 (label = reviewer name ?? 'Anonymous',
     * sublabel = "{n} stars", value = relative time).
     *
     * @return list<array{label: string, sublabel: string, value: string}>
     */
    private function recentReviewRows(): array
    {
        return Review::query()
            ->orderByDesc('review_created_at')
            ->limit(5)
            ->get()
            ->map(fn (Review $review): array => [
                'label' => $review->reviewer_display_name ?? 'Anonymous',
                'sublabel' => $review->star_rating.' stars',
                'value' => $this->relativeTime($review->review_created_at ?? $review->created_at),
            ])
            ->all();
    }

    /**
     * Compact relative-time string ("2h ago", "3d ago"), ports widgets.ts:31-47.
     */
    private function relativeTime(?Carbon $date): string
    {
        if ($date === null) {
            return '';
        }

        $seconds = Carbon::now()->getTimestamp() - $date->getTimestamp();
        if ($seconds < 60) {
            return max($seconds, 0).'s ago';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes.'m ago';
        }
        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            return $hours.'h ago';
        }
        $days = intdiv($hours, 24);
        if ($days < 7) {
            return $days.'d ago';
        }
        $weeks = intdiv($days, 7);
        if ($weeks < 5) {
            return $weeks.'w ago';
        }
        $months = intdiv($days, 30);
        if ($months < 12) {
            return $months.'mo ago';
        }

        return intdiv($days, 365).'y ago';
    }

    public function permissions(): array
    {
        return [];
    }

    /**
     * The three recurring syncs — ports inngest.ts googleBusinessProfileFunctions
     * (locations 6-hourly, reviews hourly, performance nightly), all per-tenant.
     *
     * @return array<int, array{key: string, cron: string, perTenant: bool, job: class-string<PluginScheduledJob>}>
     */
    public function scheduledTasks(): array
    {
        return [
            ['key' => 'gbp-locations-sync', 'cron' => '0 */6 * * *', 'perTenant' => true, 'job' => LocationsSyncJob::class],
            ['key' => 'gbp-reviews-sync', 'cron' => '0 * * * *', 'perTenant' => true, 'job' => ReviewsSyncJob::class],
            ['key' => 'gbp-performance-sync', 'cron' => '30 2 * * *', 'perTenant' => true, 'job' => PerformanceSyncJob::class],
        ];
    }
}
