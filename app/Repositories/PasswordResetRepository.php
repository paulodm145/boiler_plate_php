<?php

namespace App\Repositories;

class PasswordResetRepository extends Repository
{
    public function create(string $email, string $tokenHash, int $expiresInMinutes): void
    {
        $expiry = gmdate('Y-m-d H:i:s', time() + $expiresInMinutes * 60);
        $now = gmdate('Y-m-d H:i:s');

        $upsert = $this->database->dialect()->upsert(
            'password_resets',
            ['email' => $email, 'token_hash' => $tokenHash, 'expires_at' => $expiry, 'created_at' => $now],
            ['email'],
            ['token_hash', 'expires_at', 'created_at']
        );

        $this->database->execute($upsert['sql'], $upsert['params']);
    }

    public function findByToken(string $rawToken): ?array
    {
        return $this->database->fetch(
            'SELECT email, token_hash, expires_at FROM password_resets WHERE token_hash = :hash AND expires_at >= '
                . $this->database->dialect()->utcNow() . ' LIMIT 1',
            ['hash' => hash('sha256', $rawToken)]
        );
    }

    public function deleteByToken(string $rawToken): void
    {
        $this->database->execute(
            'DELETE FROM password_resets WHERE token_hash = :hash',
            ['hash' => hash('sha256', $rawToken)]
        );
    }
}
