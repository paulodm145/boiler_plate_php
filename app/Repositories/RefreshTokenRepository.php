<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Refresh tokens opacos (ADR 0001). So o SHA-256 do token e gravado; quem
 * chama passa o hash, nunca o valor puro. Tempos entram como timestamp Unix
 * (vindos do Clock) e sao gravados em UTC. token_version e a versao do
 * usuario na emissao: se a senha mudar depois, o token deixa de valer.
 *
 * Linhas devolvidas: id, user_id, family_id, token_version, expires_at, revoked_at,
 * replaced_by_id (datas em texto UTC "Y-m-d H:i:s"; use expiresAt()).
 */
class RefreshTokenRepository extends Repository
{
    private const COLUMNS = 'id, user_id, family_id, token_version, expires_at, revoked_at, replaced_by_id';
    private const USER_AGENT_MAX = 255;

    public function create(
        int $userId,
        string $tokenHash,
        string $familyId,
        int $tokenVersion,
        int $expiresAt,
        int $now,
        ?string $userAgent = null,
        ?string $ipAddress = null,
    ): int {
        $this->database->execute(
            'INSERT INTO refresh_tokens (user_id, token_hash, family_id, token_version, expires_at, user_agent, ip_address, created_at, updated_at)
             VALUES (:user_id, :token_hash, :family_id, :token_version, :expires_at, :user_agent, :ip_address, :created_at, :updated_at)',
            [
                'user_id' => $userId,
                'token_hash' => $tokenHash,
                'family_id' => $familyId,
                'token_version' => $tokenVersion,
                'expires_at' => self::utc($expiresAt),
                'user_agent' => self::userAgent($userAgent),
                'ip_address' => self::ipAddress($ipAddress),
                'created_at' => self::utc($now),
                'updated_at' => self::utc($now),
            ]
        );

        return (int) $this->database->lastInsertId();
    }

    public function findByHash(string $tokenHash): ?array
    {
        return $this->database->fetch(
            'SELECT ' . self::COLUMNS . ' FROM refresh_tokens WHERE token_hash = :hash',
            ['hash' => $tokenHash]
        );
    }

    /**
     * Busca e trava a linha ate o fim da transacao (SELECT ... FOR UPDATE),
     * para que duas rotacoes simultaneas do mesmo token se enfileirem.
     * So tem efeito dentro de Database::transaction().
     */
    public function findByHashForUpdate(string $tokenHash): ?array
    {
        return $this->database->fetch(
            'SELECT ' . self::COLUMNS . ' FROM refresh_tokens WHERE token_hash = :hash FOR UPDATE',
            ['hash' => $tokenHash]
        );
    }

    /** Marca o token como usado na rotacao; false se ja estava revogado. */
    public function markRotated(int $id, int $replacedById, int $now): bool
    {
        return $this->database->query(
            'UPDATE refresh_tokens SET revoked_at = :revoked_at, replaced_by_id = :replaced_by_id, updated_at = :updated_at
             WHERE id = :id AND revoked_at IS NULL',
            ['revoked_at' => self::utc($now), 'replaced_by_id' => $replacedById, 'updated_at' => self::utc($now), 'id' => $id]
        )->rowCount() === 1;
    }

    /** Revoga todos os tokens ainda ativos da familia; devolve quantos. */
    public function revokeFamily(string $familyId, int $now): int
    {
        return $this->database->query(
            'UPDATE refresh_tokens SET revoked_at = :revoked_at, updated_at = :updated_at
             WHERE family_id = :family_id AND revoked_at IS NULL',
            ['revoked_at' => self::utc($now), 'updated_at' => self::utc($now), 'family_id' => $familyId]
        )->rowCount();
    }

    /** Revoga todos os tokens ativos do usuario (logout geral, troca de senha). */
    public function revokeAllForUser(int $userId, int $now): int
    {
        return $this->database->query(
            'UPDATE refresh_tokens SET revoked_at = :revoked_at, updated_at = :updated_at
             WHERE user_id = :user_id AND revoked_at IS NULL',
            ['revoked_at' => self::utc($now), 'updated_at' => self::utc($now), 'user_id' => $userId]
        )->rowCount();
    }

    /**
     * Apagamento fisico dos vencidos (excecao documentada no ADR 0001: token
     * vencido nao tem valor de auditoria e a linha guarda IP/user agent).
     */
    public function pruneExpired(int $now): int
    {
        return $this->database->query(
            'DELETE FROM refresh_tokens WHERE expires_at < :now',
            ['now' => self::utc($now)]
        )->rowCount();
    }

    /** expires_at da linha como timestamp Unix (a coluna esta em UTC). */
    public static function expiresAt(array $row): int
    {
        return (int) strtotime($row['expires_at'] . ' UTC');
    }

    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    private static function userAgent(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        // Sem bytes de controle e sem UTF-8 quebrado; no maximo 255 caracteres.
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($userAgent, 'UTF-8')));

        return $clean === '' ? null : mb_substr($clean, 0, self::USER_AGENT_MAX, 'UTF-8');
    }

    private static function ipAddress(?string $ipAddress): ?string
    {
        return $ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) !== false ? $ipAddress : null;
    }
}
