<?php

declare(strict_types=1);

use App\Support\OAuth\OAuthProviderRegistry;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GoogleOAuthProvider;

require_once __DIR__.'/gbp_bootstrap.php';

it('exposes the Google OAuth endpoints and business.manage scope', function () {
    $p = new GoogleOAuthProvider;

    expect($p->key())->toBe('google')
        ->and($p->authorizationEndpoint())->toBe('https://accounts.google.com/o/oauth2/v2/auth')
        ->and($p->tokenEndpoint())->toBe('https://oauth2.googleapis.com/token')
        ->and($p->defaultScopes())->toBe(['https://www.googleapis.com/auth/business.manage']);
});

it('parses a Google token response into the core shape', function () {
    $out = (new GoogleOAuthProvider)->parseTokenResponse([
        'access_token' => 'ya29.x', 'refresh_token' => '1//r', 'expires_in' => 3599,
        'scope' => 'https://www.googleapis.com/auth/business.manage', 'token_type' => 'Bearer',
    ]);

    expect($out)->toBe([
        'access_token' => 'ya29.x',
        'refresh_token' => '1//r',
        'expires_in' => 3599,
        'scope' => 'https://www.googleapis.com/auth/business.manage',
    ]);
});

it('is registered under the google key once the plugin has booted', function () {
    gbpInstallSignedAndBoot(gbpBindTenant(pluginTestUser()->id));

    $provider = app(OAuthProviderRegistry::class)->get('google');

    expect($provider)->toBeInstanceOf(GoogleOAuthProvider::class);
});
