<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Session-authed review-reply endpoints — extracted-plugin port of core
 * tests/Feature/Plugins/GoogleBusinessProfileReplyTest.php.
 *
 * Ports core router.ts replyToReview (546) / deleteReply (663): verify the
 * review → its location → the location's connection all under the acting tenant
 * scope (404 otherwise), fetch a fresh access token, PUT/DELETE the reply against
 * the Google reviews API, then mirror the outcome locally (write/clear
 * reply_comment + reply_updated_at). Both are gated gbp.reviews.reply.rooftop by
 * the route middleware; every networked path is Http::fake()'d.
 *
 * As in GbpMutationTest: the plugin is installed+booted in beforeEach (it is not
 * in the app tree), each mutation returns the App\Support\ApiResponse envelope (so
 * happy paths assert `->assertJson(['status' => 'success'])` on top of the
 * byte-for-byte `data.*` shape), and the tenant-scoped not-found (404) and
 * validation (422) paths render as raw Laravel responses 1:1 with core (asserted
 * by status code only). Auth is a SESSION (actingAs) — never a Bearer token.
 */
beforeEach(function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));
});

/**
 * Seed an active connection with Crypt-encrypted tokens (never near expiry, so
 * getFreshAccessToken returns the stored token without a refresh round-trip).
 *
 * @param  array<string, mixed>  $overrides
 */
function gbpReplyConnection(string $userId, array $overrides = []): Connection
{
    return Connection::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'google_account_resource_name' => 'accounts/acc-1',
        'google_account_id' => 'acc-1',
        'google_account_name' => 'Test Account',
        'granted_scopes_json' => [],
        'access_token_encrypted' => Crypt::encryptString('stored-access-token'),
        'refresh_token_encrypted' => Crypt::encryptString('stored-refresh-token'),
        'access_token_expires_at' => now()->addHour(),
        'status' => 'active',
        'connected_by' => $userId,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gbpReplyLocation(Connection $connection, array $overrides = []): Location
{
    return Location::withoutTenantScope()->create(array_merge([
        'tenant_type' => $connection->tenant_type,
        'tenant_id' => $connection->tenant_id,
        'connection_id' => $connection->id,
        'google_location_resource_name' => 'locations/loc-1',
        'google_location_id' => 'loc-1',
        'title' => 'Rooftop A',
        'selected_for_sync' => true,
        'profile_json' => [],
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gbpReplyReview(Location $location, array $overrides = []): Review
{
    return Review::withoutTenantScope()->create(array_merge([
        'tenant_type' => $location->tenant_type,
        'tenant_id' => $location->tenant_id,
        'location_id' => $location->id,
        'google_review_resource_name' => 'accounts/acc-1/locations/loc-1/reviews/rev-1',
        'google_review_id' => 'rev-1',
        'reviewer_display_name' => 'Reviewer',
        'star_rating' => 4,
        'comment' => 'Nice place',
        'review_created_at' => now(),
        'raw_json' => [],
    ], $overrides));
}

// ── replyToReview (can:gbp.reviews.reply.rooftop) ────────────────────────────

it('PUTs the reply to Google and mirrors reply_comment locally', function () {
    $u = pluginTestUser();
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)));

    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response(['comment' => 'Thanks!']),
    ]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => 'Thanks!'])
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.replied', true);

    $fresh = $review->fresh();
    expect($fresh->reply_comment)->toBe('Thanks!');
    expect($fresh->reply_updated_at)->not->toBeNull();

    Http::assertSent(function ($request) {
        return $request->method() === 'PUT'
            && $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/acc-1/locations/loc-1/reviews/rev-1/reply'
            && $request['comment'] === 'Thanks!';
    });
});

it('refreshes an expiring access token before replying (fresh-token path)', function () {
    config()->set('services.gbp.client_id', 'cid');
    config()->set('services.gbp.client_secret', 'csecret');

    $u = pluginTestUser();
    // Token already expired → getFreshAccessToken must refresh via the OAuth host.
    $review = gbpReplyReview(gbpReplyLocation(
        gbpReplyConnection($u->id, ['access_token_expires_at' => now()->subMinute()])
    ));

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response([
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ]),
        'mybusiness.googleapis.com/*' => Http::response(['comment' => 'Hi']),
    ]);

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => 'Hi'])
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.replied', true);

    // The reply PUT must carry the freshly minted token.
    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'mybusiness.googleapis.com')
            && $request->hasHeader('Authorization', 'Bearer refreshed-access-token');
    });
});

it('404s replyToReview for a review belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpReplyConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $review = gbpReplyReview(gbpReplyLocation($other));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => 'Thanks!'])
        ->assertNotFound();

    Http::assertNothingSent();
});

it('rejects an empty comment with 422', function () {
    $u = pluginTestUser();
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => ''])
        ->assertUnprocessable();

    Http::assertNothingSent();
});

it('rejects a comment longer than 4096 chars with 422', function () {
    $u = pluginTestUser();
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => str_repeat('a', 4097)])
        ->assertUnprocessable();

    Http::assertNothingSent();
});

it('denies replyToReview without the reviews.reply permission', function () {
    $u = pluginTestUser('employee'); // has gbp.reviews.read but no reviews.reply
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)));

    Http::fake();

    $this->actingAs($u)
        ->postJson('/api/v1/gbp/reviews/'.$review->id.'/reply', ['comment' => 'Thanks!'])
        ->assertForbidden();

    Http::assertNothingSent();
});

// ── deleteReply (can:gbp.reviews.reply.rooftop) ──────────────────────────────

it('DELETEs the reply at Google and clears reply_comment locally', function () {
    $u = pluginTestUser();
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)), [
        'reply_comment' => 'Old reply',
        'reply_updated_at' => now(),
    ]);

    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response(null, 204),
    ]);

    $this->actingAs($u)
        ->deleteJson('/api/v1/gbp/reviews/'.$review->id.'/reply')
        ->assertOk()
        ->assertJson(['status' => 'success'])
        ->assertJsonPath('data.deleted', true);

    $fresh = $review->fresh();
    expect($fresh->reply_comment)->toBeNull();
    expect($fresh->reply_updated_at)->toBeNull();

    Http::assertSent(function ($request) {
        return $request->method() === 'DELETE'
            && $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/acc-1/locations/loc-1/reviews/rev-1/reply';
    });
});

it('404s deleteReply for a review belonging to another tenant', function () {
    $u = pluginTestUser();
    $other = gbpReplyConnection($u->id, ['tenant_id' => (string) Str::uuid()]);
    $review = gbpReplyReview(gbpReplyLocation($other), ['reply_comment' => 'Old reply']);

    Http::fake();

    $this->actingAs($u)
        ->deleteJson('/api/v1/gbp/reviews/'.$review->id.'/reply')
        ->assertNotFound();

    Http::assertNothingSent();
});

it('denies deleteReply without the reviews.reply permission', function () {
    $u = pluginTestUser('employee');
    $review = gbpReplyReview(gbpReplyLocation(gbpReplyConnection($u->id)), ['reply_comment' => 'Old reply']);

    Http::fake();

    $this->actingAs($u)
        ->deleteJson('/api/v1/gbp/reviews/'.$review->id.'/reply')
        ->assertForbidden();

    Http::assertNothingSent();
});
