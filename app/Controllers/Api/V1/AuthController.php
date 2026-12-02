<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Core\Env;
use App\Core\Jwt\JwtConfig;
use App\Core\Middleware\Api\Authenticate;
use App\Core\RateLimiter;
use App\Http\Api\ApiException;
use App\Http\Api\ApiRequest;
use App\Http\Api\ApiResponse;
use App\Http\Requests\Api\LoginRequest;
use App\Services\Auth\ApiTokenService;
use App\Services\Auth\TokenPair;
use App\Services\ServiceResult;

/**
 * Autenticacao da API (docs/adr/0001-autenticacao-jwt.md, docs/api.md).
 *
 *   POST /api/v1/auth/login       {email, password, client?: web|native}
 *   POST /api/v1/auth/refresh     refresh token no corpo (native) ou no cookie (web)
 *   POST /api/v1/auth/logout      Bearer; revoga este access token e a familia do refresh
 *   POST /api/v1/auth/logout-all  Bearer; derruba todas as sessoes da API do usuario
 *
 * Cliente web: o refresh token vai em cookie HttpOnly/Secure/SameSite=Strict no
 * Path /api/v1/auth, e todo uso do cookie exige Origin do APP_URL + o cabecalho
 * X-Requested-With: fetch (CSRF). E a unica excecao a "API sem cookie".
 */
class AuthController
{
    public const COOKIE = 'refresh_token';
    public const COOKIE_PATH = '/api/v1/auth';
    public const CSRF_HEADER_VALUE = 'fetch';

    /** Limites (ADR 0001): [tentativas, minutos]. */
    public const LOGIN_IP_EMAIL_LIMIT = [5, 15];
    public const LOGIN_IP_LIMIT = [30, 15];
    public const REFRESH_IP_LIMIT = [30, 15];

    private const STATUS_BY_CODE = ['invalid_credentials' => 401, 'invalid_refresh' => 401];

    private ?ApiTokenService $tokens;

    public function __construct(?ApiTokenService $tokens = null)
    {
        $this->tokens = $tokens;
    }

    public function login(): void
    {
        $this->throttle('api-login-ip:' . $this->clientIp(), self::LOGIN_IP_LIMIT);

        $data = (new LoginRequest())->validated($this->input());
        $emailKey = 'api-login:' . $this->clientIp() . ':' . hash('sha256', mb_strtolower($data['email'], 'UTF-8'));
        $this->throttle($emailKey, self::LOGIN_IP_EMAIL_LIMIT);

        $result = $this->tokens()->issue($data['email'], $data['password'], $this->userAgent(), $this->clientIp());

        if (!$result->isOk()) {
            ApiResponse::fromResult($result, self::STATUS_BY_CODE);

            return;
        }

        RateLimiter::clear($emailKey);
        $this->respondWithPair($result, $data['client'] === 'web');
    }

    public function refresh(): void
    {
        $this->throttle('api-refresh:' . $this->clientIp(), self::REFRESH_IP_LIMIT);

        [$refreshToken, $web] = $this->refreshTokenFromRequest(required: true);
        $result = $this->tokens()->refresh($refreshToken, $this->userAgent(), $this->clientIp());

        if (!$result->isOk()) {
            if ($web) {
                $this->forgetRefreshCookie();
            }

            ApiResponse::fromResult($result, self::STATUS_BY_CODE);

            return;
        }

        $this->respondWithPair($result, $web);
    }

    public function logout(): void
    {
        [$refreshToken, $web] = $this->refreshTokenFromRequest(required: false);

        $this->tokens()->revoke($this->claims(), $refreshToken);

        if ($web) {
            $this->forgetRefreshCookie();
        }

        ApiResponse::noContent();
    }

    public function logoutAll(): void
    {
        $result = $this->tokens()->revokeAll($this->claims());

        if ($this->cookie() !== null) {
            $this->forgetRefreshCookie();
        }

        $result->isOk() ? ApiResponse::noContent() : ApiResponse::fromResult($result);
    }

    // --- Requisicao (protected para os testes trocarem) --------------------------

    protected function input(): array
    {
        return ApiRequest::json();
    }

    protected function header(string $name): ?string
    {
        $value = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;

        return is_string($value) ? $value : null;
    }

    protected function cookie(): ?string
    {
        $value = $_COOKIE[self::COOKIE] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** REMOTE_ADDR, como o login do painel: sem proxy confiavel configurado, X-Forwarded-For e forjavel. */
    protected function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }

    protected function userAgent(): ?string
    {
        return $this->header('User-Agent');
    }

    /** @param array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} $options */
    protected function setCookie(string $value, array $options): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, $options);
        }
    }

    protected function appUrl(): string
    {
        return (string) Env::get('APP_URL', '');
    }

    protected function tokens(): ApiTokenService
    {
        return $this->tokens ??= new ApiTokenService(JwtConfig::current());
    }

    // --- Regras HTTP ----------------------------------------------------------------

    /**
     * Refresh token de UMA origem: corpo (native) ou cookie (web, com Origin e
     * cabecalho anti-CSRF). As duas juntas sao ambiguas e recusadas.
     *
     * @return array{0: ?string, 1: bool} [token, veio do cookie]
     */
    private function refreshTokenFromRequest(bool $required): array
    {
        $body = $this->input()['refresh_token'] ?? null;
        $cookie = $this->cookie();

        if ($body !== null && $cookie !== null) {
            throw new ApiException('invalid_request', 400, 'Envie o refresh token no corpo ou no cookie, não nos dois.');
        }

        if ($cookie !== null) {
            $this->assertSameOriginRequest();

            return [$cookie, true];
        }

        if ($body === null) {
            if ($required) {
                throw new ApiException('validation_failed', 422, '', ['refresh_token' => ['Informe o refresh token.']]);
            }

            return [null, false];
        }

        if (!is_string($body)) {
            throw new ApiException('validation_failed', 422, '', ['refresh_token' => ['O refresh token deve ser um texto.']]);
        }

        return [$body, false];
    }

    /** CSRF do cookie: Origin igual a de APP_URL e X-Requested-With: fetch (que um form HTML nao envia). */
    private function assertSameOriginRequest(): void
    {
        $expected = self::origin($this->appUrl());
        $origin = $this->header('Origin');

        if ($expected === null || $origin === null || !hash_equals($expected, $origin)
            || $this->header('X-Requested-With') !== self::CSRF_HEADER_VALUE) {
            throw new ApiException('forbidden', 403, 'Requisição de origem não permitida.');
        }
    }

    private function respondWithPair(ServiceResult $result, bool $web): void
    {
        /** @var TokenPair $pair */
        $pair = $result->data();

        if ($web) {
            $this->setCookie($pair->refreshToken, $this->cookieOptions(time() + $pair->refreshExpiresIn));
        }

        ApiResponse::ok($pair->toResponse(includeRefreshToken: !$web));
    }

    private function forgetRefreshCookie(): void
    {
        $this->setCookie('', $this->cookieOptions(1));
    }

    private function cookieOptions(int $expires): array
    {
        return ['expires' => $expires, 'path' => self::COOKIE_PATH, 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'];
    }

    /** @param array{0: int, 1: int} $limit */
    private function throttle(string $key, array $limit): void
    {
        [$maxAttempts, $minutes] = $limit;

        if (RateLimiter::hit($key, $minutes) > $maxAttempts) {
            throw new ApiException('too_many_requests', 429, '', [], [
                'Retry-After' => (string) max(1, RateLimiter::availableInSeconds($key)),
            ]);
        }
    }

    private function claims(): \App\Core\Jwt\Claims
    {
        // Rotas de logout ficam atras do Authenticate: sem claims aqui e erro de rota.
        return Authenticate::claims() ?? throw new ApiException('unauthenticated', 401, '', [], ['WWW-Authenticate' => 'Bearer']);
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (!isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
