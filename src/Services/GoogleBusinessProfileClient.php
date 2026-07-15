<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Services;

use App\Support\OutboundUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Authenticated Google Business Profile API client (the four Google API groups).
 *
 * Ports packages/plugins/google-business-profile/client.ts:
 *   - listGoogleBusinessProfileAccounts            -> listAccounts()
 *   - listGoogleBusinessProfileLocations           -> listLocations()
 *   - listGoogleBusinessProfileReviews             -> listReviews()
 *   - updateGoogleBusinessProfileReviewReply       -> updateReviewReply()
 *   - deleteGoogleBusinessProfileReviewReply       -> deleteReviewReply()
 *   - fetchGoogleBusinessProfileMultiDailyMetrics  -> fetchMultiDailyMetrics()
 *   - listGoogleBusinessProfileKeywordImpressions  -> listKeywordImpressions()
 *   - parseGoogleAccountId / parseGoogleLocationId -> parseAccountId() / parseLocationId()
 *   - withGoogleRetry + getRetryDelayMs            -> withRetry() / retryDelayMs()
 *   - createGoogleHttpError                        -> failed-response RuntimeException
 *
 * Every request carries the caller's bearer access token, targets a public Google
 * host (passed through App\Support\OutboundUrl::assertSafe), and is wrapped in the
 * retry/backoff loop: on a retryable status (429/500/502/503/504) it waits
 * retryDelayMs() (Retry-After header, or exponential backoff capped at 4s) and
 * retries up to MAX_ATTEMPTS; an exhausted or non-retryable failure throws a
 * RuntimeException surfacing "HTTP {status}" plus the Google error.message.
 */
final class GoogleBusinessProfileClient
{
    private const ACCOUNTS_API = 'https://mybusinessaccountmanagement.googleapis.com/v1';

    private const BUSINESS_API = 'https://mybusinessbusinessinformation.googleapis.com/v1';

    private const REVIEWS_API = 'https://mybusiness.googleapis.com/v4';

    private const PERFORMANCE_API = 'https://businessprofileperformance.googleapis.com/v1';

    /** @var list<int> */
    private const RETRYABLE = [429, 500, 502, 503, 504];

    private const MAX_ATTEMPTS = 3;

    private const TIMEOUT_SECONDS = 30;

    private const LOCATION_READ_MASK = 'name,title,storeCode,websiteUri,phoneNumbers,primaryCategory,openInfo';

    /**
     * List the Google accounts the token can manage.
     *
     * @return list<array<string, mixed>>
     */
    public function listAccounts(string $accessToken): array
    {
        $payload = $this->get($accessToken, self::ACCOUNTS_API.'/accounts');

        /** @var list<array<string, mixed>> $accounts */
        $accounts = $payload['accounts'] ?? [];

        return $accounts;
    }

    /**
     * List the locations under an account (name,title,storeCode,… read mask, pageSize=100).
     *
     * @return list<array<string, mixed>>
     */
    public function listLocations(string $accessToken, string $accountResourceName): array
    {
        $url = self::BUSINESS_API.'/'.$accountResourceName.'/locations'
            .'?readMask='.rawurlencode(self::LOCATION_READ_MASK).'&pageSize=100';

        $payload = $this->get($accessToken, $url);

        /** @var list<array<string, mixed>> $locations */
        $locations = $payload['locations'] ?? [];

        return $locations;
    }

    /**
     * List reviews for a location.
     *
     * @return list<array<string, mixed>>
     */
    public function listReviews(string $accessToken, string $accountId, string $locationId): array
    {
        $url = self::REVIEWS_API.'/accounts/'.$accountId.'/locations/'.$locationId.'/reviews';

        $payload = $this->get($accessToken, $url);

        /** @var list<array<string, mixed>> $reviews */
        $reviews = $payload['reviews'] ?? [];

        return $reviews;
    }

    /**
     * Create or update the owner reply for a review (PUT {comment} to .../reply).
     *
     * @return array<string, mixed>
     */
    public function updateReviewReply(string $accessToken, string $accountId, string $locationId, string $reviewId, string $comment): array
    {
        $url = self::REVIEWS_API.'/accounts/'.$accountId.'/locations/'.$locationId.'/reviews/'.$reviewId.'/reply';

        return $this->write($accessToken, 'PUT', $url, ['comment' => $comment]);
    }

    /**
     * Delete the owner reply for a review (DELETE .../reply).
     */
    public function deleteReviewReply(string $accessToken, string $accountId, string $locationId, string $reviewId): void
    {
        $url = self::REVIEWS_API.'/accounts/'.$accountId.'/locations/'.$locationId.'/reviews/'.$reviewId.'/reply';

        $this->write($accessToken, 'DELETE', $url);
    }

    /**
     * Fetch a multi-daily-metrics time series for a location.
     *
     * @param  list<string>  $dailyMetrics
     * @param  array{year: int, month: int, day: int}  $startDate
     * @param  array{year: int, month: int, day: int}  $endDate
     * @return list<array<string, mixed>>
     */
    public function fetchMultiDailyMetrics(string $accessToken, string $locationResourceName, array $dailyMetrics, array $startDate, array $endDate): array
    {
        $query = [];
        foreach ($dailyMetrics as $metric) {
            $query[] = 'dailyMetrics='.rawurlencode($metric);
        }
        $query[] = 'dailyRange.startDate.year='.$startDate['year'];
        $query[] = 'dailyRange.startDate.month='.$startDate['month'];
        $query[] = 'dailyRange.startDate.day='.$startDate['day'];
        $query[] = 'dailyRange.endDate.year='.$endDate['year'];
        $query[] = 'dailyRange.endDate.month='.$endDate['month'];
        $query[] = 'dailyRange.endDate.day='.$endDate['day'];

        $url = self::PERFORMANCE_API.'/'.$locationResourceName
            .':fetchMultiDailyMetricsTimeSeries?'.implode('&', $query);

        $payload = $this->get($accessToken, $url);

        /** @var list<array<string, mixed>> $series */
        $series = $payload['multiDailyMetricTimeSeries'] ?? [];

        return $series;
    }

    /**
     * List monthly search-keyword impressions for a location.
     *
     * @return list<array<string, mixed>>
     */
    public function listKeywordImpressions(string $accessToken, string $locationResourceName): array
    {
        $url = self::PERFORMANCE_API.'/'.$locationResourceName.'/searchkeywords/impressions/monthly';

        $payload = $this->get($accessToken, $url);

        /** @var list<array<string, mixed>> $counts */
        $counts = $payload['searchKeywordsCounts'] ?? [];

        return $counts;
    }

    /**
     * Last path segment of an account resource name (accounts/123 -> 123).
     */
    public static function parseAccountId(string $resourceName): string
    {
        return self::lastSegment($resourceName);
    }

    /**
     * Last path segment of a location resource name (locations/456 -> 456).
     */
    public static function parseLocationId(string $resourceName): string
    {
        return self::lastSegment($resourceName);
    }

    /**
     * Last non-empty '/'-delimited segment of $resourceName, or the whole string.
     * Mirrors core's `split('/').pop() ?? name`.
     */
    private static function lastSegment(string $resourceName): string
    {
        $parts = explode('/', $resourceName);
        $last = end($parts);

        return $last === '' ? $resourceName : $last;
    }

    /**
     * GET a JSON payload with retry/backoff.
     *
     * @return array<string, mixed>
     */
    private function get(string $accessToken, string $url): array
    {
        $safeUrl = OutboundUrl::assertSafe($url);

        $response = $this->withRetry(fn (): Response => Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->get($safeUrl));

        /** @var array<string, mixed> $payload */
        $payload = (array) $response->json();

        return $payload;
    }

    /**
     * PUT/DELETE a write with retry/backoff. A 204 (or empty body) returns [].
     *
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function write(string $accessToken, string $method, string $url, ?array $body = null): array
    {
        $safeUrl = OutboundUrl::assertSafe($url);

        $response = $this->withRetry(function () use ($accessToken, $method, $safeUrl, $body): Response {
            $request = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS);

            return $method === 'DELETE'
                ? $request->delete($safeUrl)
                : $request->put($safeUrl, $body ?? []);
        });

        if ($response->status() === 204) {
            return [];
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $response->json();

        return $payload;
    }

    /**
     * Run $op up to MAX_ATTEMPTS times, sleeping retryDelayMs() between retryable
     * failures; throw on an exhausted or non-retryable failure.
     *
     * @param  callable(): Response  $op
     */
    private function withRetry(callable $op): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $response = $op();

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $retryable = in_array($status, self::RETRYABLE, true);

            if (! $retryable || $attempt >= self::MAX_ATTEMPTS) {
                throw new RuntimeException($this->failureMessage($response));
            }

            $this->sleepMs($this->retryDelayMs($response, $attempt));
        }
    }

    /**
     * "Google Business Profile request failed with HTTP {status}[: {error.message}]".
     */
    private function failureMessage(Response $response): string
    {
        $message = 'Google Business Profile request failed with HTTP '.$response->status();

        $providerMessage = $response->json('error.message');
        if (is_string($providerMessage) && $providerMessage !== '') {
            $message .= ': '.$providerMessage;
        }

        return $message;
    }

    /**
     * Delay before the next retry: Retry-After (numeric seconds or an HTTP-date)
     * else exponential backoff min(1000 * 2^(attempt-1), 4000) ms.
     */
    private function retryDelayMs(Response $response, int $attempt): int
    {
        $retryAfter = $response->header('Retry-After');
        if ($retryAfter !== '') {
            if (is_numeric($retryAfter)) {
                $seconds = (float) $retryAfter;
                if ($seconds >= 0) {
                    return (int) round($seconds * 1000);
                }
            } else {
                $retryAt = strtotime($retryAfter);
                if ($retryAt !== false) {
                    return max(0, ($retryAt - time()) * 1000);
                }
            }
        }

        return (int) min(1000 * 2 ** ($attempt - 1), 4000);
    }

    /**
     * Sleep for $ms milliseconds. Overridable fake seam; tests fake Retry-After: 0
     * so this is a no-op.
     */
    protected function sleepMs(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }
}
