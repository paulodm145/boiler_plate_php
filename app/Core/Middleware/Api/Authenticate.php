<?php

declare(strict_types=1);

namespace App\Core\Middleware\Api;

use App\Core\Clock;
use App\Core\Jwt\Claims;
use App\Core\Jwt\Exception\InvalidTokenException;
use App\Core\Jwt\Exception\JwtConfigurationException;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtDecoder;
use App\Core\Logger;
use App\Core\Middleware\MiddlewareInterface;
use App\Http\Api\ApiException;
use App\Services\Auth\ApiTokenService;

/**
 * Autenticacao da API por access token JWT (docs/adr/0001-autenticacao-jwt.md).
 *
 * Le "Authorization: Bearer <token>", valida assinatura e claims (JwtDecoder),
 * confere denylist, usuario e token_version (ApiTokenService::userFor) e guarda
 * o usuario em self::user(). Qualquer falha responde o MESMO 401 (RFC 6750);
 * o motivo real vai so para o log. A sessao do painel nunca vale aqui.
 *
 * Escopos opcionais: Authenticate::scopes('users:write') -> 403 sem o escopo.
 */
final class Authenticate implements MiddlewareInterface
{
    /** b64token da RFC 6750, secao 2.1. */
    private const BEARER_PATTERN = '/^Bearer +([A-Za-z0-9\-._~+\/]+=*)$/iD';

    private static ?array $user = null;
    private static ?Claims $claims = null;

    /** @param list<string> $requiredScopes */
    public function __construct(
        private readonly array $requiredScopes = [],
        private readonly ?JwtDecoder $decoder = null,
        private readonly ?ApiTokenService $tokens = null,
    ) {
    }

    /** Middleware que, alem de autenticar, exige todos os escopos informados. */
    public static function scopes(string ...$scopes): self
    {
        return new self(array_values($scopes));
    }

    public function handle(array $routeParams): ?string
    {
        self::$user = null;
        self::$claims = null;

        $header = self::authorizationHeader();

        if ($header === null) {
            // Sem credencial: so "Bearer", sem error (RFC 6750, secao 3.1).
            throw self::unauthenticated('Bearer');
        }

        if (preg_match(self::BEARER_PATTERN, $header, $match) !== 1) {
            Logger::info('api_token_rejected', ['reason' => 'malformed_authorization_header']);

            throw self::unauthenticated();
        }

        try {
            [$decoder, $tokens] = $this->services();
        } catch (JwtConfigurationException $error) {
            Logger::critical('jwt_configuration_invalid', ['error' => $error->getMessage()]);

            throw new ApiException('server_error', 500);
        }

        try {
            $claims = $decoder->decode($match[1]);
        } catch (InvalidTokenException $error) {
            self::log($error);

            throw self::unauthenticated();
        }

        $user = $tokens->userFor($claims);

        if ($user === null) {
            throw self::unauthenticated();
        }

        foreach ($this->requiredScopes as $scope) {
            if (!$claims->hasScope($scope)) {
                Logger::info('api_token_rejected', ['reason' => 'insufficient_scope', 'jti' => $claims->id, 'scope' => $scope]);

                throw new ApiException('forbidden', 403, '', [], [
                    'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="' . implode(' ', $this->requiredScopes) . '"',
                ]);
            }
        }

        self::$user = ['uuid' => $user['uuid'], 'name' => $user['name'], 'email' => $user['email']];
        self::$claims = $claims;

        return null;
    }

    /** Usuario autenticado da requisicao da API (uuid, name, email), ou null. */
    public static function user(): ?array
    {
        return self::$user;
    }

    /** Claims do access token desta requisicao (logout usa o jti e o exp). */
    public static function claims(): ?Claims
    {
        return self::$claims;
    }

    /** Cabecalho Authorization; REDIRECT_ vem do repasse do .htaccess em CGI/FastCGI. */
    private static function authorizationHeader(): ?string
    {
        $value = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @return array{0: JwtDecoder, 1: ApiTokenService} */
    private function services(): array
    {
        if ($this->decoder !== null && $this->tokens !== null) {
            return [$this->decoder, $this->tokens];
        }

        $config = JwtConfig::current();

        return [
            $this->decoder ?? new JwtDecoder($config, Clock::system()),
            $this->tokens ?? new ApiTokenService($config),
        ];
    }

    private static function unauthenticated(string $challenge = 'Bearer error="invalid_token"'): ApiException
    {
        return new ApiException('unauthenticated', 401, '', [], ['WWW-Authenticate' => $challenge]);
    }

    private static function log(InvalidTokenException $error): void
    {
        match ($error->logLevel()) {
            'info' => Logger::info('api_token_rejected', $error->logContext()),
            default => Logger::warning('api_token_rejected', $error->logContext()),
        };
    }
}
