<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbGoogleBusinessProfile\Services\GoogleOAuthClient;

require_once __DIR__.'/gbp_bootstrap.php';

/**
 * Extracted-plugin port of core tests/Feature/Plugins/GoogleBusinessProfileOAuthClientTest.php.
 *
 * Pure unit coverage of GoogleOAuthClient — credentials resolution, state / PKCE
 * generation, authorize-URL building and the token exchange/refresh calls. Only the
 * namespace changed (GoogleBusinessProfile → VbGoogleBusinessProfile); behaviour is
 * byte-for-byte the in-tree original. The plugin class is loaded via the PSR-4
 * autoloader registered in gbp_bootstrap.php — no install needed.
 */

/**
 * base64url helper mirroring the client's encoding, used to compute the
 * expected PKCE challenge in-test (deterministic assertion).
 */
function gbpBase64Url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function gbpTokenBody(): array
{
    return [
        'access_token' => 'ya29.access',
        'expires_in' => 3599,
        'refresh_token' => '1//refresh',
        'scope' => GoogleOAuthClient::SCOPE,
        'token_type' => 'Bearer',
    ];
}

beforeEach(function () {
    config()->set('services.gbp.client_id', 'cid');
    config()->set('services.gbp.client_secret', 'csecret');
    putenv('GOOGLE_CLIENT_ID');
    putenv('GOOGLE_CLIENT_SECRET');
});

it('exposes credentials from config, null when either is blank', function () {
    $client = new GoogleOAuthClient;
    expect($client->credentials())->toBe(['clientId' => 'cid', 'clientSecret' => 'csecret']);

    config()->set('services.gbp.client_secret', '');
    putenv('GOOGLE_CLIENT_SECRET');
    expect((new GoogleOAuthClient)->credentials())->toBeNull();
});

it('generates a base64url state and PKCE verifier (url-safe, no padding)', function () {
    $client = new GoogleOAuthClient;

    $state = $client->generateState();
    $verifier = $client->generatePkceVerifier();

    expect($state)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and($verifier)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and($state)->not->toBe($client->generateState());
});

it('creates a deterministic base64url(sha256(verifier)) PKCE challenge', function () {
    $client = new GoogleOAuthClient;
    $verifier = 'known-verifier-value';

    $expected = gbpBase64Url(hash('sha256', $verifier, true));

    expect($client->createPkceChallenge($verifier))->toBe($expected)
        ->and($client->createPkceChallenge($verifier))->toBe($expected);
});

it('builds an authorize URL with S256, scope, state and PKCE params', function () {
    $client = new GoogleOAuthClient;

    $url = $client->buildAuthorizeUrl([
        'redirectUri' => 'https://app.example.com/gbp/callback',
        'state' => 'state-token-123',
        'codeChallenge' => 'challenge-abc',
    ]);

    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($url)->toContain('code_challenge_method=S256')
        ->and($url)->toContain('code_challenge=challenge-abc')
        ->and($url)->toContain('state=state-token-123')
        ->and($url)->toContain('response_type=code')
        ->and($url)->toContain('access_type=offline')
        ->and($url)->toContain('include_granted_scopes=true')
        ->and($url)->toContain('prompt=consent')
        ->and($url)->toContain('client_id=cid')
        ->and($url)->toContain('scope='.rawurlencode(GoogleOAuthClient::SCOPE))
        ->and($url)->toContain('redirect_uri='.rawurlencode('https://app.example.com/gbp/callback'));
});

it('throws when credentials are absent on buildAuthorizeUrl', function () {
    config()->set('services.gbp.client_id', '');
    putenv('GOOGLE_CLIENT_ID');

    (new GoogleOAuthClient)->buildAuthorizeUrl([
        'redirectUri' => 'https://app.example.com/cb',
        'state' => 's',
        'codeChallenge' => 'c',
    ]);
})->throws(RuntimeException::class, 'GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET must be set');

it('exchanges an authorization code for a token, sending code_verifier when present', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(gbpTokenBody())]);

    $token = (new GoogleOAuthClient)->exchangeCode([
        'code' => 'auth-code',
        'redirectUri' => 'https://app.example.com/gbp/callback',
        'codeVerifier' => 'the-verifier',
    ]);

    expect($token['access_token'])->toBe('ya29.access')
        ->and($token['refresh_token'])->toBe('1//refresh')
        ->and($token['token_type'])->toBe('Bearer');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://oauth2.googleapis.com/token'
            && $request->method() === 'POST'
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'auth-code'
            && $request['client_id'] === 'cid'
            && $request['client_secret'] === 'csecret'
            && $request['redirect_uri'] === 'https://app.example.com/gbp/callback'
            && $request['code_verifier'] === 'the-verifier';
    });
});

it('omits code_verifier from the exchange body when not provided', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(gbpTokenBody())]);

    (new GoogleOAuthClient)->exchangeCode([
        'code' => 'auth-code',
        'redirectUri' => 'https://app.example.com/gbp/callback',
    ]);

    Http::assertSent(function ($request) {
        return $request->url() === 'https://oauth2.googleapis.com/token'
            && ! isset($request['code_verifier'])
            && $request['grant_type'] === 'authorization_code';
    });
});

it('refreshes a token, sending grant_type=refresh_token', function () {
    Http::fake(['oauth2.googleapis.com/*' => Http::response(gbpTokenBody())]);

    $token = (new GoogleOAuthClient)->refreshToken('1//refresh');

    expect($token['access_token'])->toBe('ya29.access');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://oauth2.googleapis.com/token'
            && $request->method() === 'POST'
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === '1//refresh'
            && $request['client_id'] === 'cid'
            && $request['client_secret'] === 'csecret';
    });
});

it('throws when credentials are absent on refreshToken', function () {
    config()->set('services.gbp.client_id', '');
    putenv('GOOGLE_CLIENT_ID');

    (new GoogleOAuthClient)->refreshToken('1//refresh');
})->throws(RuntimeException::class, 'GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET must be set');
