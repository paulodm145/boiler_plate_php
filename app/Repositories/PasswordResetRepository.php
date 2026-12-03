<?php

namespace App\Repositories;

use App\Models\PasswordReset;

class PasswordResetRepository extends Repository
{
    protected string $model = PasswordReset::class;

    // Um pedido por e-mail: o novo substitui o anterior (upsert, SQL do dialect).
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
        return $this->query()
            ->select('email', 'token_hash', 'expires_at')
            ->where('token_hash', hash('sha256', $rawToken))
            ->whereRaw('expires_at >= ' . $this->database->dialect()->utcNow())
            ->first()?->toArray();
    }

    public function deleteByToken(string $rawToken): void
    {
        $this->query()->where('token_hash', hash('sha256', $rawToken))->delete();
    }

}
