<?php

namespace App\Lock;

/** GET_LOCK de sessao. O MySQL limita o nome a 64 caracteres: nome maior vira hash. */
final class MySqlLockProvider extends DatabaseLockProvider
{
    private const MAX_NAME = 64;

    protected function tryLock(string $name): bool
    {
        $row = $this->database->fetch('SELECT GET_LOCK(:name, 0) AS locked', ['name' => self::lockName($name)]);

        return (int) ($row['locked'] ?? 0) === 1;
    }

    protected function unlock(string $name): bool
    {
        $row = $this->database->fetch('SELECT RELEASE_LOCK(:name) AS released', ['name' => self::lockName($name)]);

        return (int) ($row['released'] ?? 0) === 1;
    }

    public static function lockName(string $name): string
    {
        return strlen($name) <= self::MAX_NAME ? $name : 'lock:' . sha1($name);
    }
}
