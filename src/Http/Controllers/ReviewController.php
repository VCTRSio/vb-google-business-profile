<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GbpSyncService;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleBusinessProfileClient;

/**
 * Session-authed /api/v1/gbp/reviews endpoints. Ports core router.ts listReviews
 * (201) and syncReviews (451): list reviews for the tenant (optionally scoped to
 * a location, newest-first, limited 1..200 default 50; the unrepliedOnly filter
 * is applied AFTER the limit — verbatim with core router.ts:242-244) and trigger
 * a reviews sync for a location. Each route is gated on its core permission by
 * the route middleware; every query is auto-scoped to the acting tenant via
 * BelongsToTenant.
 */
class ReviewController extends Controller
{
    /**
     * GET /api/v1/gbp/reviews?locationId&unrepliedOnly&limit
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'locationId' => 'sometimes|uuid',
            'unrepliedOnly' => 'sometimes|boolean',
            'limit' => 'sometimes|integer|min:1|max:200',
        ]);

        $rows = Review::query()
            ->when(
                isset($validated['locationId']),
                fn ($q) => $q->where('location_id', $validated['locationId']),
            )
            ->orderByDesc('review_created_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        if ($request->boolean('unrepliedOnly')) {
            $rows = $rows->whereNull('reply_comment')->values();
        }

        $reviews = $rows->map(fn (Review $r): array => [
            'id' => $r->id,
            'reviewerDisplayName' => $r->reviewer_display_name,
            'starRating' => $r->star_rating,
            'comment' => $r->comment,
            'replyComment' => $r->reply_comment,
            'reviewCreatedAt' => $r->review_created_at,
            'replyUpdatedAt' => $r->reply_updated_at,
            'googleReviewId' => $r->google_review_id,
            'googleReviewResourceName' => $r->google_review_resource_name,
            'locationId' => $r->location_id,
        ])->all();

        return ApiResponse::success(['reviews' => $reviews]);
    }

    /**
     * POST /api/v1/gbp/locations/{locationId}/sync-reviews
     *
     * Trigger a reviews sync for one location. Mirrors core syncReviews
     * (router.ts:451): findOrFail the location under the tenant scope (404
     * otherwise), then delegate to GbpSyncService::syncReviews with the caller as
     * actor. Gated gbp.reviews.reply.rooftop by the route middleware.
     */
    public function syncReviews(GbpSyncService $sync, string $locationId): JsonResponse
    {
        /** @var Location $location */
        $location = Location::query()->findOrFail($locationId);

        $result = $sync->syncReviews(
            $location->id,
            $location->tenant_type,
            $location->tenant_id,
            app(TenantContext::class)->userId(),
        );

        return ApiResponse::success(['reviewsSynced' => $result['reviewsSynced']]);
    }

    /**
     * POST /api/v1/gbp/reviews/{reviewId}/reply {comment}
     *
     * Post or update the owner reply on a Google review. Mirrors core
     * replyToReview (router.ts:546): resolve the review, its location, and the
     * location's connection — all under the acting tenant scope (404 otherwise) —
     * fetch a fresh access token, PUT the reply to Google, then mirror
     * reply_comment / reply_updated_at locally. Gated gbp.reviews.reply.rooftop by
     * the route middleware.
     */
    public function replyToReview(Request $request, GbpSyncService $sync, string $reviewId): JsonResponse
    {
        $validated = $request->validate([
            'comment' => ['required', 'string', 'min:1', 'max:4096'],
        ]);

        /** @var Review $review */
        $review = Review::query()->findOrFail($reviewId);

        /** @var Location $location */
        $location = Location::query()->findOrFail($review->location_id);

        /** @var Connection $connection */
        $connection = Connection::query()->findOrFail($location->connection_id);

        $accessToken = $sync->getFreshAccessToken($connection);

        app(GoogleBusinessProfileClient::class)->updateReviewReply(
            $accessToken,
            $connection->google_account_id,
            $location->google_location_id,
            $review->google_review_id,
            $validated['comment'],
        );

        $review->reply_comment = $validated['comment'];
        $review->reply_updated_at = now();
        $review->save();

        return ApiResponse::success(['replied' => true]);
    }

    /**
     * DELETE /api/v1/gbp/reviews/{reviewId}/reply
     *
     * Delete the owner reply on a Google review. Mirrors core deleteReply
     * (router.ts:663): same review → location → connection tenant-scoped resolve
     * (404 otherwise), fetch a fresh access token, DELETE the reply at Google, then
     * clear reply_comment / reply_updated_at locally. Gated
     * gbp.reviews.reply.rooftop by the route middleware.
     */
    public function deleteReply(GbpSyncService $sync, string $reviewId): JsonResponse
    {
        /** @var Review $review */
        $review = Review::query()->findOrFail($reviewId);

        /** @var Location $location */
        $location = Location::query()->findOrFail($review->location_id);

        /** @var Connection $connection */
        $connection = Connection::query()->findOrFail($location->connection_id);

        $accessToken = $sync->getFreshAccessToken($connection);

        app(GoogleBusinessProfileClient::class)->deleteReviewReply(
            $accessToken,
            $connection->google_account_id,
            $location->google_location_id,
            $review->google_review_id,
        );

        $review->reply_comment = null;
        $review->reply_updated_at = null;
        $review->save();

        return ApiResponse::success(['deleted' => true]);
    }
}
