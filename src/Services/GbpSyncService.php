<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Services;

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Models\IntegrationRun;
use App\Plugins\PluginSettings;
use App\Support\Integration\IntegrationRunRecorder;
use App\Support\EntityReferenceService;
use App\Support\Scopes\TenantScope;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Connection;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Location;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\OauthState;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\PerformanceMetric;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\Review;
use Vctrs\Plugins\VbGoogleBusinessProfile\Models\SyncRun;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRating;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;

/**
 * Orchestrates Google Business Profile syncs (locations, reviews, reporting).
 *
 * Task 2 lands only getFreshAccessToken (ports service.ts::
 * getFreshGoogleBusinessProfileAccessToken); the sync methods that consume it
 * land in Task 4.
 */
final class GbpSyncService
{
    /**
     * Refresh a token this many seconds before its recorded expiry.
     */
    private const REFRESH_SKEW_SECONDS = 5 * 60;

    /** Integration Fabric cadences (seconds) — arm expected_next_at for the Health Monitor. */
    private const CADENCE_LOCATIONS_SECONDS = 6 * 3600;   // 21600

    private const CADENCE_REVIEWS_SECONDS = 3600;         // 1h

    private const CADENCE_PERFORMANCE_SECONDS = 24 * 3600; // 86400

    /**
     * Daily performance metrics fetched per location (ports service.ts:26
     * DEFAULT_DAILY_METRICS — order-preserving).
     *
     * @var list<string>
     */
    private const DEFAULT_DAILY_METRICS = [
        'WEBSITE_CLICKS',
        'CALL_CLICKS',
        'BUSINESS_DIRECTION_REQUESTS',
        'BUSINESS_IMPRESSIONS_DESKTOP_MAPS',
        'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH',
        'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
        'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
    ];

    public function __construct(
        private readonly GoogleOAuthClient $oauth,
        private readonly GoogleBusinessProfileClient $client,
    ) {}

    /**
     * Atomically consume an oauth_state by its opaque token.
     *
     * Ports service.ts::consumeGoogleBusinessProfileOauthState (36): fetch the row
     * that is unconsumed AND unexpired; if found, stamp consumed_at (mirrors
     * markGoogleBusinessProfileOauthStateConsumed, tenant-scoped by the row's own
     * tenant) and return it; otherwise null. The SELECT is tenant-unscoped because
     * the public callback runs with no tenant context — the state token itself is
     * the capability and the row carries the tenant it belongs to.
     */
    public function consumeOauthState(string $state): ?OauthState
    {
        // QOL DIVERGENCE (#6): public callback, no tenant context — the token IS the
        // capability. Bypass fail-closed RLS for both the lookup and the consume-write.
        return SystemContext::runUnscoped(function () use ($state) {
            /** @var OauthState|null $record */
            $record = OauthState::query()->withoutGlobalScope(TenantScope::class)
                ->where('state', $state)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->first();

            if ($record === null) {
                return null;
            }

            $record->forceFill(['consumed_at' => now()])->save();

            return $record;
        });
    }

    /**
     * Discover the token's Google accounts and upsert one connection per account.
     *
     * Ports service.ts::upsertGoogleBusinessProfileConnections (95): list the
     * accounts the access token can manage, Crypt-encrypt the token pair, and for
     * each account upsert on (tenant, google_account_id) — updating an existing
     * row's tokens/metadata + re-activating it, or inserting a fresh active
     * connection. Returns the affected connections (one per account).
     *
     * @param  array{tenantId: string, tenantType: string, userId: string, accessToken: string, refreshToken: string, accessTokenExpiresAt: ?\DateTimeInterface, grantedScopes: list<string>}  $input
     * @return list<Connection>
     */
    public function upsertConnections(array $input): array
    {
        $accounts = $this->client->listAccounts($input['accessToken']);
        $encryptedAccessToken = Crypt::encryptString($input['accessToken']);
        $encryptedRefreshToken = Crypt::encryptString($input['refreshToken']);

        $rows = [];

        foreach ($accounts as $account) {
            $googleAccountId = GoogleBusinessProfileClient::parseAccountId((string) ($account['name'] ?? ''));

            /** @var Connection|null $existing */
            $existing = Connection::query()->withoutGlobalScope(TenantScope::class)
                ->where('tenant_type', $input['tenantType'])
                ->where('tenant_id', $input['tenantId'])
                ->where('google_account_id', $googleAccountId)
                ->first();

            $values = [
                'google_account_resource_name' => $account['name'] ?? '',
                'google_account_name' => $account['accountName'] ?? null,
                'granted_scopes_json' => $input['grantedScopes'],
                'access_token_encrypted' => $encryptedAccessToken,
                'refresh_token_encrypted' => $encryptedRefreshToken,
                'access_token_expires_at' => $input['accessTokenExpiresAt'],
                'status' => 'active',
                'connected_by' => $input['userId'],
            ];

            if ($existing !== null) {
                $existing->forceFill($values)->save();
                $rows[] = $existing;

                continue;
            }

            $rows[] = Connection::query()->withoutGlobalScope(TenantScope::class)->forceCreate(array_merge($values, [
                'tenant_type' => $input['tenantType'],
                'tenant_id' => $input['tenantId'],
                'google_account_id' => $googleAccountId,
            ]));
        }

        return $rows;
    }

    /**
     * Return a usable access token for the connection, refreshing + re-persisting
     * the stored tokens when the current one is within 5 minutes of expiry.
     *
     * @throws RuntimeException when the connection is not active
     */
    public function getFreshAccessToken(Connection $connection): string
    {
        if ($connection->status !== 'active') {
            throw new RuntimeException('Google Business Profile connection is not active');
        }

        $expiresAt = $connection->access_token_expires_at;
        $needsRefresh = $expiresAt !== null
            && $expiresAt->getTimestamp() - now()->getTimestamp() < self::REFRESH_SKEW_SECONDS;

        if (! $needsRefresh) {
            return Crypt::decryptString($connection->access_token_encrypted);
        }

        $refreshToken = Crypt::decryptString($connection->refresh_token_encrypted);
        $refreshed = $this->oauth->refreshToken($refreshToken);

        $nextAccessToken = $refreshed['access_token'];
        $nextRefreshToken = $refreshed['refresh_token'] ?? $refreshToken;

        $connection->access_token_encrypted = Crypt::encryptString($nextAccessToken);
        $connection->refresh_token_encrypted = Crypt::encryptString($nextRefreshToken);
        $connection->access_token_expires_at = now()->addSeconds($refreshed['expires_in']);
        $connection->save();

        return $nextAccessToken;
    }

    /**
     * Mirror the account's locations into google_business_profile_locations.
     *
     * Ports service.ts::syncGoogleBusinessProfileLocations (223): refreshes the
     * token, opens a `locations` sync_run, upserts every location on
     * (tenant, google_location_id), stamps the connection's
     * last_locations_synced_at, and closes the run success/failed.
     *
     * @return array{runId: string, locationsSynced: int}
     *
     * @throws Throwable re-raised after the run is marked failed
     */
    public function syncLocations(Connection $connection, ?string $actorId = null): array
    {
        $accessToken = $this->getFreshAccessToken($connection);

        // QOL DIVERGENCE: core reads settings.autoSyncNewLocations (service.ts:232)
        // to seed a NEW location's selected_for_sync, but its manifest declares the
        // setting with no admin UI. The PHP port surfaces it as an admin setting
        // (added to the manifest in Task 8) and honors it here. Resolved under the
        // connection's own tenant (mirrors core passing the connection's tenant to
        // resolvePluginSettings) so it is correct regardless of the ambient context
        // (cron SystemContext / connect callback / request TenantContext).
        $autoSyncNewLocations = SystemContext::runAsTenant(
            $connection->tenant_type,
            $connection->tenant_id,
            fn (): bool => (app(PluginSettings::class)->resolve('vb-google-business-profile')['autoSyncNewLocations'] ?? true) !== false,
        );

        $run = $this->openRun([
            'tenant_type' => $connection->tenant_type,
            'tenant_id' => $connection->tenant_id,
            'connection_id' => $connection->id,
            'sync_type' => 'locations',
            'triggered_by' => $actorId,
        ]);

        // Open the fabric run under the connection's own tenant (mirrors the
        // PluginSettings resolution above) so BelongsToTenant auto-stamps the
        // correct tenant regardless of the ambient context (cron SystemContext /
        // connect callback / request TenantContext / bare service tests).
        $fabric = SystemContext::runAsTenant(
            $connection->tenant_type,
            $connection->tenant_id,
            fn (): IntegrationRun => app(IntegrationRunRecorder::class)
                ->start('gbp_locations_sync', (string) $connection->id, $actorId ?? 'schedule'),
        );

        try {
            $locations = $this->client->listLocations($accessToken, $connection->google_account_resource_name);

            $recordsUpserted = 0;

            foreach ($locations as $location) {
                $googleLocationId = GoogleBusinessProfileClient::parseLocationId((string) ($location['name'] ?? ''));

                /** @var Location|null $existing */
                $existing = Location::query()->withoutGlobalScope(TenantScope::class)
                    ->where('tenant_type', $connection->tenant_type)
                    ->where('tenant_id', $connection->tenant_id)
                    ->where('google_location_id', $googleLocationId)
                    ->first();

                // A NEW location defaults to autoSyncNewLocations; an existing row
                // keeps whatever value it already has (never re-flipped by a sync).
                $selectedForSync = $existing !== null ? $existing->selected_for_sync : $autoSyncNewLocations;

                $values = [
                    'tenant_type' => $connection->tenant_type,
                    'tenant_id' => $connection->tenant_id,
                    'connection_id' => $connection->id,
                    'google_location_resource_name' => $location['name'] ?? '',
                    'google_location_id' => $googleLocationId,
                    'title' => $location['title'] ?? $googleLocationId,
                    'store_code' => $location['storeCode'] ?? null,
                    'phone_number' => $location['phoneNumbers']['primaryPhone'] ?? null,
                    'website_url' => $location['websiteUri'] ?? null,
                    'primary_category' => $location['primaryCategory']['displayName'] ?? null,
                    'open_info_status' => $location['openInfo']['status'] ?? null,
                    'selected_for_sync' => $selectedForSync,
                    'profile_json' => $location,
                    'last_synced_at' => now(),
                ];

                if ($existing !== null) {
                    $existing->forceFill($values)->save();
                    $locationRow = $existing;
                } else {
                    $locationRow = Location::query()->withoutGlobalScope(TenantScope::class)->forceCreate($values);
                }

                $this->linkLocationToRooftop($locationRow);

                $recordsUpserted++;
            }

            $connection->forceFill(['last_locations_synced_at' => now()])->save();

            $this->closeRunSuccess($run, count($locations), $recordsUpserted);

            $fabric->succeed(['locationsSynced' => count($locations)], self::CADENCE_LOCATIONS_SECONDS);

            return ['runId' => $run->id, 'locationsSynced' => count($locations)];
        } catch (Throwable $error) {
            $this->closeRunFailed($run, $error);
            $fabric->fail($error, self::CADENCE_LOCATIONS_SECONDS);
            throw $error;
        }
    }

    /**
     * Best-effort: materialize the de-facto join between a mirrored Google location and
     * its rooftop tenant as an entity_references edge, so any sibling can discover a
     * rooftop's GBP locations (forTarget('rooftop', tid)) without importing gbp models.
     * Idempotent (unique 7-tuple index); guarded so a link failure never aborts the sync.
     */
    private function linkLocationToRooftop(Location $location): void
    {
        try {
            app(EntityReferenceService::class)->link(
                (string) $location->tenant_type,
                (string) $location->tenant_id,
                GbpRelation::LOCATION_SOURCE_TYPE,
                (string) $location->id,
                GbpRelation::ROOFTOP_TARGET_TYPE,
                (string) $location->tenant_id,
                GbpRelation::MIRRORS,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Mirror a location's Google reviews into google_business_profile_reviews.
     *
     * Ports service.ts::syncGoogleBusinessProfileReviews (354). The initial
     * location SELECT is tenant-scoped by the caller-supplied (tenantType,
     * tenantId) — a stale/hostile id can't sync a location under another tenant
     * (service.ts:357-360). Loads the location's active connection, opens a
     * `reviews` sync_run, upserts every review on (tenant, google_review_id),
     * stamps the location + connection timestamps, and closes the run.
     *
     * @return array{runId: string, reviewsSynced: int}
     *
     * @throws Throwable re-raised after the run is marked failed
     */
    public function syncReviews(string $locationId, string $tenantType, string $tenantId, ?string $actorId = null): array
    {
        $location = $this->findTenantLocation($locationId, $tenantType, $tenantId);
        $connection = $this->loadActiveConnection($location);

        $accessToken = $this->getFreshAccessToken($connection);

        $run = $this->openRun([
            'tenant_type' => $location->tenant_type,
            'tenant_id' => $location->tenant_id,
            'connection_id' => $connection->id,
            'location_id' => $location->id,
            'sync_type' => 'reviews',
            'triggered_by' => $actorId,
        ]);

        // Fabric run under the location's own tenant (see syncLocations note).
        $fabric = SystemContext::runAsTenant(
            $location->tenant_type,
            $location->tenant_id,
            fn (): IntegrationRun => app(IntegrationRunRecorder::class)
                ->start('gbp_reviews_sync', (string) $location->id, $actorId ?? 'schedule'),
        );

        try {
            $reviews = $this->client->listReviews(
                $accessToken,
                $connection->google_account_id,
                $location->google_location_id,
            );

            $recordsUpserted = 0;

            foreach ($reviews as $review) {
                $name = (string) ($review['name'] ?? '');
                $googleReviewId = $review['reviewId'] ?? (GoogleBusinessProfileClient::parseLocationId($name) ?: $name);

                $rating = GbpRating::fromGoogle($review['starRating'] ?? null);

                $values = [
                    'tenant_type' => $location->tenant_type,
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'google_review_resource_name' => $review['name'] ?? '',
                    'google_review_id' => $googleReviewId,
                    'reviewer_display_name' => $review['reviewer']['displayName'] ?? null,
                    'reviewer_profile_photo_url' => $review['reviewer']['profilePhotoUrl'] ?? null,
                    'star_rating' => $rating,
                    'comment' => $review['comment'] ?? null,
                    'review_created_at' => $this->toDate($review['createTime'] ?? null),
                    'review_updated_at' => $this->toDate($review['updateTime'] ?? null),
                    'reply_comment' => $review['reviewReply']['comment'] ?? null,
                    'reply_updated_at' => $this->toDate($review['reviewReply']['updateTime'] ?? null),
                    'raw_json' => $review,
                    'last_synced_at' => now(),
                ];

                // Atomic dedup keyed on the (tenant_id, google_review_id) unique index.
                // firstOrCreate → createOrFirst catches a concurrent insert's unique
                // violation (in a savepoint) and re-selects the winner's row, so a
                // racing cron + manual sync can never double-insert. wasRecentlyCreated
                // is true ONLY for the call that actually inserted the row, so the
                // reputation events fire exactly once regardless of the race.
                $reviewRow = Review::query()->withoutGlobalScope(TenantScope::class)->firstOrCreate(
                    [
                        'tenant_type' => $location->tenant_type,
                        'tenant_id' => $location->tenant_id,
                        'google_review_id' => $googleReviewId,
                    ],
                    $values,
                );

                if ($reviewRow->wasRecentlyCreated) {
                    $this->fireReputationEvents($reviewRow, $location, $rating, $actorId);
                } else {
                    // Already present (or lost the insert race): refresh the mirrored
                    // fields without re-firing events (preserves re-sync update behavior).
                    $reviewRow->forceFill($values)->save();
                }

                $recordsUpserted++;
            }

            $location->forceFill(['last_synced_at' => now()])->save();
            $connection->forceFill(['last_reviews_synced_at' => now()])->save();

            $this->closeRunSuccess($run, count($reviews), $recordsUpserted);

            $fabric->succeed(['reviewsSynced' => count($reviews)], self::CADENCE_REVIEWS_SECONDS);

            return ['runId' => $run->id, 'reviewsSynced' => count($reviews)];
        } catch (Throwable $error) {
            $this->closeRunFailed($run, $error);
            $fabric->fail($error, self::CADENCE_REVIEWS_SECONDS);
            throw $error;
        }
    }

    /**
     * Best-effort reputation events for a newly-inserted review (never fired on re-sync
     * of an already-seen review, so it is idempotent). A feed event for every new review;
     * an additional high-priority TaskRequested for a 1-2 star review. Guarded — an
     * outbox/feed failure never aborts the sync.
     */
    private function fireReputationEvents(Review $review, Location $location, int $rating, ?string $actorId): void
    {
        $tt = (string) $location->tenant_type;
        $tid = (string) $location->tenant_id;
        $actor = ($actorId !== null && $actorId !== '') ? $actorId : TenantContext::SYSTEM_ACTOR;
        $actorType = ($actorId !== null && $actorId !== '') ? 'user' : 'system';
        $isLowStar = $rating >= 1 && $rating <= 2;
        $starLabel = $rating >= 1 ? $rating.'★' : 'unrated';
        $title = (string) $location->title;

        try {
            event(new FeedEventRequested(
                tenantType: $tt,
                tenantId: $tid,
                actorType: $actorType,
                actorId: $actor,
                sourceType: GbpRelation::REVIEW_SOURCE_TYPE,
                sourceId: (string) $review->id,
                pluginNamespace: GbpRelation::PLUGIN_NAMESPACE,
                eventType: $isLowStar ? GbpRelation::FEED_REVIEW_LOW_STAR : GbpRelation::FEED_REVIEW_RECEIVED,
                summary: "New {$starLabel} Google review at {$title}",
                priority: $isLowStar ? 'high' : 'normal',
                detailPayload: [
                    'rating' => $rating,
                    'location_id' => (string) $location->id,
                    'google_review_id' => (string) $review->google_review_id,
                ],
            ));

            if ($isLowStar) {
                $reviewer = ($review->reviewer_display_name !== null && $review->reviewer_display_name !== '')
                    ? $review->reviewer_display_name : 'A Google user';
                $excerpt = ($review->comment !== null && $review->comment !== '')
                    ? ' — "'.mb_strimwidth((string) $review->comment, 0, 140, '…').'"' : '';
                event(new TaskRequested(
                    pluginNamespace: GbpRelation::PLUGIN_NAMESPACE,
                    tenantType: $tt,
                    tenantId: $tid,
                    requestedBy: $actor,
                    title: "Respond to {$rating}★ Google review at {$title}",
                    description: "{$reviewer} left a {$rating}★ review{$excerpt}",
                    priority: 'high',
                ));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Rebuild a location's performance rows for the requested window.
     *
     * Ports service.ts::syncGoogleBusinessProfilePerformance (535). Tenant-scoped
     * location SELECT + active connection, then fetches the daily-metrics time
     * series and monthly keyword impressions, HARD-DELETES the location's existing
     * performance rows (service.ts:613), reinserts one row per daily datedValue
     * and one per keyword month, stamps the connection, and closes the run.
     * records_fetched == records_upserted == inserted row count (service.ts:676).
     *
     * @param  array{year: int, month: int, day: int}  $startDate
     * @param  array{year: int, month: int, day: int}  $endDate
     * @return array{runId: string, metricRowsSynced: int}
     *
     * @throws Throwable re-raised after the run is marked failed
     */
    public function syncPerformance(string $locationId, string $tenantType, string $tenantId, array $startDate, array $endDate, ?string $actorId = null): array
    {
        $location = $this->findTenantLocation($locationId, $tenantType, $tenantId);
        $connection = $this->loadActiveConnection($location);

        $accessToken = $this->getFreshAccessToken($connection);

        $run = $this->openRun([
            'tenant_type' => $location->tenant_type,
            'tenant_id' => $location->tenant_id,
            'connection_id' => $connection->id,
            'location_id' => $location->id,
            'sync_type' => 'performance',
            'triggered_by' => $actorId,
        ]);

        // Fabric run under the location's own tenant (see syncLocations note).
        $fabric = SystemContext::runAsTenant(
            $location->tenant_type,
            $location->tenant_id,
            fn (): IntegrationRun => app(IntegrationRunRecorder::class)
                ->start('gbp_performance_sync', (string) $location->id, $actorId ?? 'schedule'),
        );

        try {
            $series = $this->client->fetchMultiDailyMetrics(
                $accessToken,
                $location->google_location_resource_name,
                self::DEFAULT_DAILY_METRICS,
                $startDate,
                $endDate,
            );
            $keywords = $this->client->listKeywordImpressions(
                $accessToken,
                $location->google_location_resource_name,
            );

            $recordsUpserted = 0;

            // Hard-delete the location's existing rows (tenant-scoped) then reinsert.
            PerformanceMetric::query()->withoutGlobalScope(TenantScope::class)
                ->where('tenant_type', $location->tenant_type)
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->delete();

            foreach ($series as $metric) {
                foreach ($metric['timeSeries']['datedValues'] ?? [] as $point) {
                    $date = $point['date'] ?? null;
                    if (! is_array($date) || ! isset($date['year'], $date['month'], $date['day'])) {
                        continue;
                    }

                    PerformanceMetric::query()->withoutGlobalScope(TenantScope::class)->forceCreate([
                        'tenant_type' => $location->tenant_type,
                        'tenant_id' => $location->tenant_id,
                        'location_id' => $location->id,
                        'metric_key' => $metric['dailyMetric'] ?? null,
                        'bucket_start' => $this->utcDate((int) $date['year'], (int) $date['month'], (int) $date['day']),
                        'metric_value' => (float) ($point['value'] ?? 0),
                        'raw_json' => $point,
                        'last_synced_at' => now(),
                    ]);

                    $recordsUpserted++;
                }
            }

            foreach ($keywords as $keyword) {
                foreach ($keyword['monthlySearchKeywordCounts'] ?? [] as $monthly) {
                    $month = $monthly['month'] ?? null;
                    if (! is_array($month) || ! isset($month['year'], $month['month'])) {
                        continue;
                    }

                    PerformanceMetric::query()->withoutGlobalScope(TenantScope::class)->forceCreate([
                        'tenant_type' => $location->tenant_type,
                        'tenant_id' => $location->tenant_id,
                        'location_id' => $location->id,
                        'metric_key' => 'SEARCH_KEYWORD_IMPRESSIONS',
                        'dimension_key' => 'search_keyword',
                        'dimension_value' => $keyword['searchKeyword'] ?? null,
                        'bucket_start' => $this->utcDate((int) $month['year'], (int) $month['month'], 1),
                        'metric_value' => (float) ($monthly['insightsValue']['value'] ?? 0),
                        'raw_json' => $monthly,
                        'last_synced_at' => now(),
                    ]);

                    $recordsUpserted++;
                }
            }

            $connection->forceFill(['last_reporting_synced_at' => now()])->save();

            $this->closeRunSuccess($run, $recordsUpserted, $recordsUpserted);

            $fabric->succeed(['metricRowsSynced' => $recordsUpserted], self::CADENCE_PERFORMANCE_SECONDS);

            return ['runId' => $run->id, 'metricRowsSynced' => $recordsUpserted];
        } catch (Throwable $error) {
            $this->closeRunFailed($run, $error);
            $fabric->fail($error, self::CADENCE_PERFORMANCE_SECONDS);
            throw $error;
        }
    }

    /**
     * The authed Google API client, consumed by the Task 4 sync methods.
     */
    protected function client(): GoogleBusinessProfileClient
    {
        return $this->client;
    }

    /**
     * Tenant-scoped location lookup (service.ts:363-377). Rejects a location under
     * another tenant.
     *
     * @throws RuntimeException when no matching location exists for the tenant
     */
    private function findTenantLocation(string $locationId, string $tenantType, string $tenantId): Location
    {
        $location = Location::query()->withoutGlobalScope(TenantScope::class)
            ->where('id', $locationId)
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($location === null) {
            throw new RuntimeException('Google Business Profile location not found');
        }

        return $location;
    }

    /**
     * Load the location's owning connection and assert it is active
     * (service.ts:379-396).
     *
     * @throws RuntimeException when the connection is missing or not active
     */
    private function loadActiveConnection(Location $location): Connection
    {
        $connection = Connection::query()->withoutGlobalScope(TenantScope::class)
            ->where('id', $location->connection_id)
            ->where('tenant_type', $location->tenant_type)
            ->where('tenant_id', $location->tenant_id)
            ->first();

        if ($connection === null) {
            throw new RuntimeException('Google Business Profile connection not found');
        }
        if ($connection->status !== 'active') {
            throw new RuntimeException('Google Business Profile connection is not active');
        }

        return $connection;
    }

    /**
     * Insert a `running` sync_run row.
     *
     * @param  array{tenant_type: string, tenant_id: string, sync_type: string, connection_id?: string, location_id?: string, triggered_by?: string|null}  $attrs
     */
    private function openRun(array $attrs): SyncRun
    {
        return SyncRun::query()->withoutGlobalScope(TenantScope::class)->forceCreate(array_merge($attrs, [
            'status' => 'running',
            'started_at' => now(),
        ]));
    }

    private function closeRunSuccess(SyncRun $run, int $recordsFetched, int $recordsUpserted): void
    {
        $run->forceFill([
            'status' => 'success',
            'records_fetched' => $recordsFetched,
            'records_upserted' => $recordsUpserted,
            'completed_at' => now(),
        ])->save();
    }

    private function closeRunFailed(SyncRun $run, Throwable $error): void
    {
        // QOL DIVERGENCE (core action-item row f): core leaves the
        // `error_details_json jsonb NOT NULL DEFAULT '{}'` column at its empty
        // default on every failed run (the column is dead — never written), so a
        // failed sync carries only the flat `error_summary` string. PHP writes a
        // bounded, structured detail blob (exception class basename, message,
        // sync_type, connection_id, failed_at, and a non-zero code) — enough to
        // debug a failure WITHOUT dumping a full stack trace (which could be large
        // and leak filesystem paths). All three sync methods funnel through here.
        $details = [
            'exception' => class_basename($error),
            'message' => $error->getMessage(),
            'sync_type' => $run->sync_type,
            'connection_id' => $run->connection_id,
            'failed_at' => now()->toIso8601String(),
        ];
        if ($error->getCode() !== 0) {
            $details['code'] = $error->getCode();
        }

        $run->forceFill([
            'status' => 'failed',
            'error_summary' => $error->getMessage(),
            'error_details_json' => $details,
            'completed_at' => now(),
        ])->save();
    }

    /**
     * Parse an RFC-3339 timestamp into a Carbon, or null when absent/blank.
     */
    private function toDate(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    /**
     * Midnight-UTC Carbon for a Y/M/D (mirrors core's Date.UTC bucket_start).
     */
    private function utcDate(int $year, int $month, int $day): Carbon
    {
        return Carbon::create($year, $month, $day, 0, 0, 0, 'UTC');
    }
}
