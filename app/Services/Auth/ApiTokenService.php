<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Clock;
use App\Core\Jwt\Base64Url;
use App\Core\Jwt\Claims;
use App\Core\Jwt\JwtConfig;
use App\Core\Jwt\JwtEncoder;
use App\Core\Logger;
use App\Database\Database;
use App\Helpers\Uuid;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\RevokedAccessTokenRepository;
use App\Repositories\UserRepository;
use App\Services\ServiceResult;
use InvalidArgumentException;
use Throwable;

/**
 * Regras dos tokens da API (ADR 0001): login, rotacao do refresh token com
 * deteccao de reuso, logout (denylist do jti + familia) e logout geral
 * (token_version). Toda falha volta como ServiceResult com codigo generico;
 * o motivo real vai so para o log, sem token nenhum.
 *
 * Codigos: invalid_credentials (login), invalid_refresh (refresh), unauthenticated.
 */
final class ApiTokenService
{
    private const REFRESH_TOKEN_BYTES = 32;
    private const PRUNE_ONE_IN = 50;

    /**
     * Hash bcrypt de um valor aleatorio descartado: o login de e-mail inexistente
     * roda password_verify contra ele e custa o mesmo que o de e-mail existente.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$10$dIhXRLDgJ/6ZxTsRCmwxN.2chj6y4CqClHto2yRzyVwlkrz...iMa';

    private Database $database;
    private Clock $clock;
    private UserRepository $users;
    private RefreshTokenRepository $refreshTokens;
    private RevokedAccessTokenRepository $denylist;
    private JwtEncoder $encoder;

    public function __construct(private readonly JwtConfig $config, ?Database $database = null, ?Clock $clock = null)
    {
        $this->database = $database ?? Database::shared();
        $this->clock = $clock ?? Clock::system();
        $this->users = new UserRepository($this->database);
        $this->refreshTokens = new RefreshTokenRepository($this->database);
        $this->denylist = new RevokedAccessTokenRepository($this->database);
        $this->encoder = new JwtEncoder($config);
    }

    /** Login da API: ok(TokenPair) ou invalid_credentials, igual para e-mail inexistente e senha errada. */
    public function issue(
        string $email,
        #[\SensitiveParameter] string $password,
        ?string $userAgent = null,
        ?string $ipAddress = null,
    ): ServiceResult {
        $user = $this->users->findByEmail($email);

        if ($user === null) {
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            Logger::info('api_login_failed', ['reason' => 'unknown_email']);

            return ServiceResult::fail('invalid_credentials', 'E-mail ou senha inválidos.');
        }

        if (!$this->users->verifyPassword($password, $user)) {
            Logger::info('api_login_failed', ['reason' => 'wrong_password', 'user' => $user['uuid']]);

            return ServiceResult::fail('invalid_credentials', 'E-mail ou senha inválidos.');
        }

        $user = $this->users->findForTokenById((int) $user['id']);
        $pair = $this->database->transaction(
            fn (): TokenPair => $this->newPair($user, Uuid::v4(), $userAgent, $ipAddress)
        );

        $this->pruneSometimes();

        return ServiceResult::ok($pair);
    }

    /**
     * Rotacao: o token usado e revogado e um novo da mesma familia e emitido,
     * numa transacao com SELECT ... FOR UPDATE. Token ja usado de novo = roubo:
     * a familia inteira cai e o log registra warning.
     */
    public function refresh(
        #[\SensitiveParameter] string $refreshToken,
        ?string $userAgent = null,
        ?string $ipAddress = null,
    ): ServiceResult {
        $hash = self::hashRefreshToken($refreshToken);

        if ($hash === null) {
            Logger::info('api_refresh_failed', ['reason' => 'malformed']);

            return self::invalidRefresh();
        }

        return $this->database->transaction(function () use ($hash, $userAgent, $ipAddress): ServiceResult {
            $row = $this->refreshTokens->findByHashForUpdate($hash);
            $now = $this->clock->now();

            if ($row === null) {
                Logger::info('api_refresh_failed', ['reason' => 'unknown_token']);

                return self::invalidRefresh();
            }

            $user = $this->users->findForTokenById((int) $row['user_id']);
            $context = ['family' => $row['family_id'], 'user' => $user['uuid'] ?? null];

            // Vencido primeiro: um token rotacionado que ja venceu e so vencido (ADR 0001).
            if ($now >= RefreshTokenRepository::expiresAt($row)) {
                Logger::info('api_refresh_failed', ['reason' => 'expired'] + $context);

                return self::invalidRefresh();
            }

            if ($row['revoked_at'] !== null && $row['replaced_by_id'] !== null) {
                // Ja rotacionado e usado de novo: alguem tem uma copia (roubo).
                $this->refreshTokens->revokeFamily($row['family_id'], $now);
                Logger::warning('refresh_token_reuse', $context);

                return self::invalidRefresh();
            }

            if ($row['revoked_at'] !== null) {
                // Revogado por logout, logout geral ou queda da familia: nao e reuso.
                Logger::info('api_refresh_failed', ['reason' => 'revoked'] + $context);

                return self::invalidRefresh();
            }

            if ($user === null || (int) $user['token_version'] !== (int) $row['token_version']) {
                // Senha trocada ou logout geral depois da emissao.
                $this->refreshTokens->revokeFamily($row['family_id'], $now);
                Logger::info('api_refresh_failed', ['reason' => 'stale_token_version'] + $context);

                return self::invalidRefresh();
            }

            $pair = $this->newPair($user, $row['family_id'], $userAgent, $ipAddress, (int) $row['id']);

            return ServiceResult::ok($pair);
        });
    }

    /**
     * Usuario dono de um access token ja verificado (assinatura e claims), ou
     * null se o token foi revogado (denylist), a versao mudou ou o usuario sumiu.
     */
    public function userFor(Claims $claims): ?array
    {
        $context = ['jti' => $claims->id];

        if ($this->denylist->contains($claims->id)) {
            Logger::info('api_token_rejected', ['reason' => 'revoked'] + $context);

            return null;
        }

        $user = $this->users->findForTokenByUuid($claims->subject);

        if ($user === null) {
            Logger::info('api_token_rejected', ['reason' => 'unknown_user'] + $context);

            return null;
        }

        if ((int) $user['token_version'] !== $claims->tokenVersion) {
            Logger::info('api_token_rejected', ['reason' => 'stale_token_version', 'user' => $user['uuid']] + $context);

            return null;
        }

        return $user;
    }

    /**
     * Logout deste dispositivo: o jti vai para a denylist ate o exp e, se o
     * cliente mandou o refresh token, a familia dele e revogada (so se for do
     * mesmo usuario).
     */
    public function revoke(Claims $claims, #[\SensitiveParameter] ?string $refreshToken = null): ServiceResult
    {
        $this->denylist->add($claims->id, $claims->expiresAt);

        $hash = $refreshToken === null ? null : self::hashRefreshToken($refreshToken);
        $row = $hash === null ? null : $this->refreshTokens->findByHash($hash);

        if ($row !== null) {
            $owner = $this->users->findForTokenById((int) $row['user_id']);

            if (($owner['uuid'] ?? null) === $claims->subject) {
                $this->refreshTokens->revokeFamily($row['family_id'], $this->clock->now());
            } else {
                Logger::warning('api_logout_foreign_refresh_token', ['jti' => $claims->id, 'user' => $claims->subject]);
            }
        }

        return ServiceResult::ok();
    }

    /** Logout de todos os dispositivos: sobe token_version e revoga todos os refresh tokens. */
    public function revokeAll(Claims $claims): ServiceResult
    {
        $user = $this->users->findForTokenByUuid($claims->subject);

        if ($user === null) {
            return ServiceResult::fail('unauthenticated');
        }

        $this->database->transaction(function () use ($user, $claims): void {
            $this->users->incrementTokenVersion((int) $user['id']);
            $this->refreshTokens->revokeAllForUser((int) $user['id'], $this->clock->now());
            $this->denylist->add($claims->id, $claims->expiresAt);
        });

        Logger::info('api_logout_all', ['user' => $user['uuid']]);

        return ServiceResult::ok();
    }

    /** Limpeza fisica dos vencidos (script de cron e chamada oportunista). */
    public function pruneExpired(): array
    {
        $now = $this->clock->now();

        return [
            'refresh_tokens' => $this->refreshTokens->pruneExpired($now),
            'revoked_access_tokens' => $this->denylist->pruneExpired($now),
        ];
    }

    /** Emite access + refresh; com $rotatedId, marca o token anterior como substituido. */
    private function newPair(array $user, string $familyId, ?string $userAgent, ?string $ipAddress, ?int $rotatedId = null): TokenPair
    {
        $now = $this->clock->now();
        $refreshToken = Base64Url::encode(random_bytes(self::REFRESH_TOKEN_BYTES));
        $version = (int) $user['token_version'];

        $newId = $this->refreshTokens->create(
            (int) $user['id'],
            hash('sha256', $refreshToken),
            $familyId,
            $version,
            $now + $this->config->refreshTtl,
            $now,
            $userAgent,
            $ipAddress,
        );

        if ($rotatedId !== null && !$this->refreshTokens->markRotated($rotatedId, $newId, $now)) {
            // Impossivel com o FOR UPDATE; se acontecer, nada de par novo.
            throw new InvalidArgumentException('refresh token ja rotacionado');
        }

        $accessToken = $this->encoder->encode(Claims::issue($this->config, $now, (string) $user['uuid'], $version));

        return new TokenPair($accessToken, $this->config->accessTtl, $refreshToken, $this->config->refreshTtl);
    }

    /** SHA-256 do refresh token, ou null se ele nao tem o formato emitido (32 bytes em base64url). */
    private static function hashRefreshToken(#[\SensitiveParameter] string $refreshToken): ?string
    {
        if (strlen($refreshToken) !== 43) {
            return null;
        }

        try {
            Base64Url::decode($refreshToken);
        } catch (InvalidArgumentException) {
            return null;
        }

        return hash('sha256', $refreshToken);
    }

    private static function invalidRefresh(): ServiceResult
    {
        return ServiceResult::fail('invalid_refresh', 'Sessão expirada. Faça login novamente.');
    }

    /** ~2% das emissoes limpam os vencidos, para hospedagem sem cron; falha so vai para o log. */
    private function pruneSometimes(): void
    {
        if (mt_rand(1, self::PRUNE_ONE_IN) !== 1) {
            return;
        }

        try {
            $this->pruneExpired();
        } catch (Throwable $error) {
            Logger::warning('api_token_prune_failed', ['error' => $error->getMessage()]);
        }
    }
}
