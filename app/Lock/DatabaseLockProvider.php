<?php

namespace App\Lock;

use App\Database\Database;

/**
 * Base dos locks de sessao no banco (advisory lock no Postgres, GET_LOCK no
 * MySQL). O banco nao conhece token, entao o token e guardado aqui, por
 * nome, e conferido no release. Os dois bancos deixam a mesma sessao pegar o
 * mesmo lock de novo; o mapa em memoria e o que torna o lock nao reentrante,
 * igual ao Redis.
 */
abstract class DatabaseLockProvider implements LockProvider
{
    /** @var array<string, string> nome => token dos locks segurados por esta conexao */
    private array $held = [];

    public function __construct(protected readonly Database $database)
    {
    }

    public function acquire(string $name, int $ttlSeconds): ?string
    {
        if (isset($this->held[$name]) || !$this->tryLock($name)) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $this->held[$name] = $token;

        return $token;
    }

    public function release(string $name, string $token): bool
    {
        if (!isset($this->held[$name]) || !hash_equals($this->held[$name], $token)) {
            return false;
        }

        unset($this->held[$name]);

        return $this->unlock($name);
    }

    abstract protected function tryLock(string $name): bool;

    abstract protected function unlock(string $name): bool;
}
