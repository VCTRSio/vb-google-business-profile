<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use Illuminate\Support\Env;

/**
 * Resolves the app-wide Google OAuth client credentials from
 * config('services.gbp.*') with a GOOGLE_CLIENT_ID/SECRET env fallback. These
 * seed each core OAuthConnection's client_id + encrypted client_secret at connect
 * time (env-sourced BYOK storage — no per-tenant credential UI).
 */
final class GoogleCredentials
{
    /** @return array{clientId: string, clientSecret: string}|null */
    public static function resolve(): ?array
    {
        $clientId = self::value('services.gbp.client_id', 'GOOGLE_CLIENT_ID');
        $clientSecret = self::value('services.gbp.client_secret', 'GOOGLE_CLIENT_SECRET');

        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        return ['clientId' => $clientId, 'clientSecret' => $clientSecret];
    }

    private static function value(string $configKey, string $envKey): string
    {
        $value = config($configKey) ?? Env::get($envKey);

        return is_string($value) ? trim($value) : '';
    }
}
