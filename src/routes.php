<?php

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\ConnectionController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\LocationController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\OauthController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\ReportingController;
use Vctrs\Plugins\VbGoogleBusinessProfile\Http\Controllers\ReviewController;

// ── Session-authed /api/v1/gbp/* endpoints (extracted-plugin browser surface) ─
//
// Ports core router.ts getConnectionStatus / listLocations / listReviews /
// getReportingOverview / getSyncRuns (+ the mutations below). Runs under the
// core `session-api` group (auth:sanctum resolving the browser `web` session +
// the `tenant` group for TenantContext + the #6 GUC), mirroring vb-hrizn — the
// extracted React UI fetches these as the logged-in user. Each route is gated on
// its core permission; every read is auto-scoped to the acting tenant via
// BelongsToTenant. Responses use the App\Support\ApiResponse envelope.
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/gbp')->name('gbp.api.')->group(function () {
        // Begin the OAuth connect flow. Ports the now-removed dead web POST connect
        // route → getConnectPath, now enveloped: returns { data: { authorizeUrl } } and
        // the ESM UI navigates the browser to Google via window.location.href (the
        // client-fetch analog of the old redirect()->away()).
        Route::post('/connect', [OauthController::class, 'getConnectPath'])
            ->middleware('can:gbp.connect.rooftop')->name('connect');

        Route::get('/connections', [ConnectionController::class, 'status'])
            ->middleware('can:gbp.settings.read.rooftop')->name('connections');
        Route::get('/locations', [LocationController::class, 'index'])
            ->middleware('can:gbp.locations.read.rooftop')->name('locations');
        Route::get('/reviews', [ReviewController::class, 'index'])
            ->middleware('can:gbp.reviews.read.rooftop')->name('reviews');
        Route::get('/reporting', [ReportingController::class, 'overview'])
            ->middleware('can:gbp.reporting.read.rooftop')->name('reporting');
        Route::get('/sync-runs', [ConnectionController::class, 'syncRuns'])
            ->middleware('can:gbp.settings.read.rooftop')->name('syncRuns');

        // ── Mutations (ports core router.ts syncLocations 363 /
        // setLocationSyncSelection 400 / syncReviews 451 / syncPerformance 491 /
        // disconnect 772). Each findOrFails its target under the tenant scope.
        Route::post('/connections/{connectionId}/sync-locations', [ConnectionController::class, 'syncLocations'])
            ->middleware('can:gbp.locations.sync.rooftop')
            ->where('connectionId', '[0-9a-f-]{36}')->name('connections.syncLocations');
        Route::post('/connections/{connectionId}/disconnect', [ConnectionController::class, 'disconnect'])
            ->middleware('can:gbp.settings.write.rooftop')
            ->where('connectionId', '[0-9a-f-]{36}')->name('connections.disconnect');
        Route::post('/locations/{locationId}/selection', [LocationController::class, 'setLocationSyncSelection'])
            ->middleware('can:gbp.locations.sync.rooftop')
            ->where('locationId', '[0-9a-f-]{36}')->name('locations.selection');
        Route::post('/locations/{locationId}/sync-reviews', [ReviewController::class, 'syncReviews'])
            ->middleware('can:gbp.reviews.reply.rooftop')
            ->where('locationId', '[0-9a-f-]{36}')->name('locations.syncReviews');

        // ── Review replies (ports core router.ts replyToReview 546 / deleteReply
        // 663). Each resolves the review → its location → the location's connection
        // under the tenant scope, then PUTs/DELETEs the reply at Google and mirrors
        // reply_comment/reply_updated_at locally.
        Route::post('/reviews/{reviewId}/reply', [ReviewController::class, 'replyToReview'])
            ->middleware('can:gbp.reviews.reply.rooftop')
            ->where('reviewId', '[0-9a-f-]{36}')->name('reviews.reply');
        Route::delete('/reviews/{reviewId}/reply', [ReviewController::class, 'deleteReply'])
            ->middleware('can:gbp.reviews.reply.rooftop')
            ->where('reviewId', '[0-9a-f-]{36}')->name('reviews.deleteReply');
        Route::post('/locations/{locationId}/sync-performance', [LocationController::class, 'syncPerformance'])
            ->middleware('can:gbp.locations.sync.rooftop')
            ->where('locationId', '[0-9a-f-]{36}')->name('locations.syncPerformance');
    });

// Google's OAuth redirect target. PUBLIC — web+auth only, NO tenant middleware:
// the tenant is resolved from the persisted oauth_authorization_requests row
// inside OAuthConnectionManager::handleCallback().
Route::middleware(['web', 'auth'])
    ->get('/integrations/google-business-profile/callback', [OauthController::class, 'callback'])
    ->name('gbp.oauth.callback');
