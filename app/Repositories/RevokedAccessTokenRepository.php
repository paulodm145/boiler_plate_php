<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Jwt\Claims;
use App\Models\RevokedAccessToken;
use InvalidArgumentException;

/**
 * Denylist de access tokens (ADR 0001): o jti de um token encerrado no logout
 * fica aqui ate o exp dele. Implementacao em banco (MySQL ou PostgreSQL)
 * enquanto o projeto nao tem Redis; uma versao Redis tera os mesmos metodos
 * publicos, com TTL = exp - agora.
 */
class RevokedAccessTokenRepository extends Repository
{
    protected string $model = RevokedAccessToken::class;

    // Upsert (o mesmo jti pode ser revogado duas vezes): SQL do dialect.
    public function add(string $jti, int $expiresAt): void
    {
        self::assertJti($jti);

        $upsert = $this->database->dialect()->upsert(
            'revoked_access_tokens',
            ['jti' => $jti, 'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt)],
            ['jti'],
            ['expires_at']
        );

        $this->database->execute($upsert['sql'], $upsert['params']);
    }

    /**
     * Presente = revogado, mesmo depois do exp (a essa altura o token ja seria
     * recusado como expirado; a limpeza e so manutencao).
     */
    public function contains(string $jti): bool
    {
        self::assertJti($jti);

        return $this->query()->where('jti', $jti)->exists();
    }

    public function pruneExpired(int $now): int
    {
        return $this->query()
            ->where('expires_at', '<', gmdate('Y-m-d H:i:s', $now))
            ->delete();
    }

    private static function assertJti(string $jti): void
    {
        if (preg_match(Claims::JTI_PATTERN, $jti) !== 1) {
            throw new InvalidArgumentException('jti invalido.');
        }
    }
}
