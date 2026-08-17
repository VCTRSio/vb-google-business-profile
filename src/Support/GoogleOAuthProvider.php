<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use App\Support\OAuth\OAuthProvider;

/**
 * Google's OAuth 2.0 endpoints + token-response shape for the core
 * App\Support\OAuth\OAuthConnectionManager. Registered into the core
 * OAuthProviderRegistry by the plugin ServiceProvider under the 'google' key.
 *
 * Google-specific authorize params (access_type=offline, prompt=consent,
 * include_granted_scopes) are NOT expressible through this interface; the connect
 * controller appends them to the URL that beginAuthorization() returns.
 */
final class GoogleOAuthProvider implements OAuthProvider
{
    public const KEY = 'google';

    public const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    public function key(): string
    {
        return self::KEY;
    }

    public function authorizationEndpoint(): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    public function tokenEndpoint(): string
    {
        return 'https://oauth2.googleapis.com/token';
    }

    /** @return list<string> */
    public function defaultScopes(): array
    {
        return [self::SCOPE];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{access_token:string,refresh_token:?string,expires_in:?int,scope:?string}
     */
    public function parseTokenResponse(array $body): array
    {
        return [
            'access_token' => (string) ($body['access_token'] ?? ''),
            'refresh_token' => $body['refresh_token'] ?? null,
            'expires_in' => isset($body['expires_in']) ? (int) $body['expires_in'] : null,
            'scope' => $body['scope'] ?? null,
        ];
    }
}
