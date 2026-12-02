<?php

namespace App\Lock;

/** Advisory lock de sessao; o nome vira um bigint por hashtextextended(). */
final class PostgresLockProvider extends DatabaseLockProvider
{
    protected function tryLock(string $name): bool
    {
        $row = $this->database->fetch(
            'SELECT pg_try_advisory_lock(hashtextextended(:name, 0)) AS locked',
            ['name' => $name]
        );

        return ($row['locked'] ?? false) === true;
    }

    protected function unlock(string $name): bool
    {
        $row = $this->database->fetch(
            'SELECT pg_advisory_unlock(hashtextextended(:name, 0)) AS released',
            ['name' => $name]
        );

        return ($row['released'] ?? false) === true;
    }
}
