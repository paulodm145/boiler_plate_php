<?php

namespace App\Storage\GoogleDrive;

use App\Http\Client\HttpClient;

/**
 * Autorizacao OAuth 2.0 com PKCE (S256) para obter o refresh token de uma conta
 * Google, usada por scripts/drive-authorize.php. O redirect e para o loopback
 * (http://127.0.0.1:<porta>): a pessoa cola no terminal a URL em que o navegador parou.
 */
final class GoogleOAuthFlow
{
    public const AUTHORIZE_URI = 'https://accounts.google.com/o/oauth2/v2/auth';

    private function __construct()
    {
    }

    public static function codeVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function authorizationUrl(string $clientId, string $redirectUri, string $scope, string $state, string $challenge): string
    {
        return self::AUTHORIZE_URI . '?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'access_type' => 'offline',
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Codigo da URL de retorno, ou null se nao tem codigo ou o state nao confere. */
    public static function codeFromRedirect(string $url, string $state): ?string
    {
        parse_str((string) parse_url(trim($url), PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;

        return is_string($code) && $code !== '' && hash_equals($state, (string) ($query['state'] ?? '')) ? $code : null;
    }

    public static function exchangeCode(HttpClient $http, string $clientId, string $clientSecret, string $redirectUri, string $code, string $verifier): string
    {
        $data = GoogleAccessToken::postForm($http, GoogleAccessToken::TOKEN_URI, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'code' => $code,
            'code_verifier' => $verifier,
        ], 'refresh_token');

        return (string) $data['refresh_token'];
    }
}
