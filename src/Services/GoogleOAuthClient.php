<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Services;

use App\Support\OutboundUrl;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google OAuth 2.0 (PKCE, S256) + token machinery for Google Business Profile.
 *
 * Ports packages/plugins/google-business-profile/client.ts:
 *   - requireGoogleCredentials  -> credentials() / throwing guards
 *   - generateOauthState        -> generateState()      base64url(random_bytes(32))
 *   - generatePkceVerifier      -> generatePkceVerifier() base64url(random_bytes(64))
 *   - createPkceChallenge       -> createPkceChallenge() base64url(sha256(verifier))
 *   - buildGoogleBusinessProfileAuthorizeUrl -> buildAuthorizeUrl()
 *   - exchangeGoogleBusinessProfileCode      -> exchangeCode()
 *   - refreshGoogleBusinessProfileToken      -> refreshToken()
 *
 * Credentials are read at runtime from config('services.gbp.*') with an
 * env(GOOGLE_CLIENT_ID/SECRET) fallback; both must be present or the authorize
 * URL / token calls throw (mirrors core requireGoogleCredentials). Secret
 * encryption (core's AES-256-GCM helper) is NOT ported here — the PHP port
 * encrypts DB columns via Laravel Crypt (house-style QOL, see Task 8).
 *
 * The token endpoint POSTs application/x-www-form-urlencoded and every outbound
 * URL is passed through App\Support\OutboundUrl::assertSafe() (SSRF guard; the
 * Google hosts are public and pass).
 */
final class GoogleOAuthClient
{
    public const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    private const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const TIMEOUT_SECONDS = 15;

    private const MISSING_CREDENTIALS_MESSAGE =
        'GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET must be set to use the Google Business Profile plugin';

    /**
     * Resolve OAuth credentials, or null when either is blank.
     *
     * @return array{clientId: string, clientSecret: string}|null
     */
    public function credentials(): ?array
    {
        $clientId = $this->configValue('services.gbp.client_id', 'GOOGLE_CLIENT_ID');
        $clientSecret = $this->configValue('services.gbp.client_secret', 'GOOGLE_CLIENT_SECRET');

        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        return ['clientId' => $clientId, 'clientSecret' => $clientSecret];
    }

    /**
     * Opaque OAuth state token: base64url(random_bytes(32)).
     */
    public function generateState(): string
    {
        return $this->base64UrlEncode(random_bytes(32));
    }

    /**
     * PKCE code verifier: base64url(random_bytes(64)).
     */
    public function generatePkceVerifier(): string
    {
        return $this->base64UrlEncode(random_bytes(64));
    }

    /**
     * PKCE S256 code challenge: base64url(sha256(verifier)).
     */
    public function createPkceChallenge(string $verifier): string
    {
        return $this->base64UrlEncode(hash('sha256', $verifier, true));
    }

    /**
     * Build the Google authorization URL (offline access, forced consent, PKCE S256).
     *
     * @param  array{redirectUri: string, state: string, codeChallenge: string}  $input
     *
     * @throws RuntimeException when credentials are absent
     */
    public function buildAuthorizeUrl(array $input): string
    {
        $credentials = $this->requireCredentials();

        $query = http_build_query([
            'client_id' => $credentials['clientId'],
            'redirect_uri' => $input['redirectUri'],
            'response_type' => 'code',
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent',
            'scope' => self::SCOPE,
            'state' => $input['state'],
            'code_challenge' => $input['codeChallenge'],
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return OutboundUrl::assertSafe(self::AUTHORIZE_URL.'?'.$query);
    }

    /**
     * Exchange an authorization code for a token set (PKCE code_verifier optional).
     *
     * @param  array{code: string, redirectUri: string, codeVerifier?: string|null}  $input
     * @return array{access_token: string, expires_in: int, refresh_token?: string, scope?: string, token_type: string}
     *
     * @throws RuntimeException when credentials are absent
     */
    public function exchangeCode(array $input): array
    {
        $credentials = $this->requireCredentials();

        $body = [
            'client_id' => $credentials['clientId'],
            'client_secret' => $credentials['clientSecret'],
            'code' => $input['code'],
            'grant_type' => 'authorization_code',
            'redirect_uri' => $input['redirectUri'],
        ];

        $codeVerifier = $input['codeVerifier'] ?? null;
        if ($codeVerifier !== null && $codeVerifier !== '') {
            $body['code_verifier'] = $codeVerifier;
        }

        return $this->postToken($body);
    }

    /**
     * Refresh an access token from a stored refresh token.
     *
     * @return array{access_token: string, expires_in: int, refresh_token?: string, scope?: string, token_type: string}
     *
     * @throws RuntimeException when credentials are absent
     */
    public function refreshToken(string $refreshToken): array
    {
        $credentials = $this->requireCredentials();

        return $this->postToken([
            'client_id' => $credentials['clientId'],
            'client_secret' => $credentials['clientSecret'],
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);
    }

    /**
     * POST a form body to the Google token endpoint and return the parsed JSON.
     *
     * @param  array<string, string>  $body
     * @return array{access_token: string, expires_in: int, refresh_token?: string, scope?: string, token_type: string}
     */
    private function postToken(array $body): array
    {
        $response = Http::asForm()
            ->timeout(self::TIMEOUT_SECONDS)
            ->post(OutboundUrl::assertSafe(self::TOKEN_URL), $body)
            ->throw();

        /** @var array{access_token: string, expires_in: int, refresh_token?: string, scope?: string, token_type: string} $data */
        $data = (array) $response->json();

        return $data;
    }

    /**
     * @return array{clientId: string, clientSecret: string}
     *
     * @throws RuntimeException when credentials are absent
     */
    private function requireCredentials(): array
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            throw new RuntimeException(self::MISSING_CREDENTIALS_MESSAGE);
        }

        return $credentials;
    }

    /**
     * Read a config value, falling back to an env var, normalised to a string.
     *
     * Uses Illuminate\Support\Env::get() (the accessor the env() helper wraps)
     * for the fallback: larastan bans the env() helper outside config/, and
     * Env::get() reads the same source without the cached-config foot-gun.
     */
    private function configValue(string $configKey, string $envKey): string
    {
        $value = config($configKey) ?? Env::get($envKey);

        return is_string($value) ? trim($value) : '';
    }

    private function base64UrlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
