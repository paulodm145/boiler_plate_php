<?php

declare(strict_types=1);

use App\Core\Config;
use App\Lock\Lock;
use App\Lock\LockManager;
use App\Lock\MySqlLockProvider;
use App\Lock\PostgresLockProvider;

echo "\nLock\n";

$makeLockProvider = static function () {
    $database = testConnection();

    return $database->driver() === 'pgsql'
        ? new PostgresLockProvider($database)
        : new MySqlLockProvider($database);
};

lockProviderContract('Lock (' . (getenv('TEST_DB_CONNECTION') ?: 'mysql') . ')', $makeLockProvider);

it('LockManager escolhe o provider pelo driver do banco', function (): void {
    $database = testConnection();
    $provider = (new LockManager($database))->provider();
    $expected = $database->driver() === 'pgsql' ? PostgresLockProvider::class : MySqlLockProvider::class;

    assertSame($expected, get_class($provider));
});

it('LOCK_DRIVER=redis ainda nao implementado da erro claro', function (): void {
    try {
        Config::set('lock.driver', 'redis');
        (new LockManager(testConnection()))->provider();
        throw new RuntimeException('deveria ter lancado');
    } catch (RuntimeException $exception) {
        assertContains('redis ainda nao implementado', $exception->getMessage());
    } finally {
        Config::reset('lock');
    }
});

it('driver de lock desconhecido da erro com o valor', function (): void {
    try {
        Config::set('lock.driver', 'memcached');
        assertThrows(fn () => (new LockManager(testConnection()))->provider());
    } finally {
        Config::reset('lock');
    }
});

it('Lock::acquire e release pela fachada', function () use ($makeLockProvider): void {
    Lock::swap($makeLockProvider());
    $other = $makeLockProvider();

    try {
        $lock = Lock::acquire('fachada-' . bin2hex(random_bytes(4)));
        assertTrue($lock !== null);
        assertSame(null, $other->acquire($lock->name(), 30));
        $lock->release();
        $lock->release();   // idempotente
        $token = $other->acquire($lock->name(), 30);
        assertTrue(is_string($token));
        $other->release($lock->name(), $token);
    } finally {
        Lock::reset();
    }
});

it('Lock::attempt roda o callback e libera no fim', function () use ($makeLockProvider): void {
    Lock::swap($makeLockProvider());
    $name = 'attempt-' . bin2hex(random_bytes(4));
    $ran = false;

    try {
        assertTrue(Lock::attempt($name, function () use (&$ran): void {
            $ran = true;
        }));
        assertTrue($ran);
        assertTrue(Lock::acquire($name) !== null, 'liberado depois do callback');
    } finally {
        Lock::reset();
    }
});

it('Lock::attempt libera mesmo quando o callback lanca', function () use ($makeLockProvider): void {
    Lock::swap($makeLockProvider());
    $name = 'attempt-throw-' . bin2hex(random_bytes(4));

    try {
        assertThrows(fn () => Lock::attempt($name, function (): void {
            throw new RuntimeException('falhou');
        }));
        $lock = Lock::acquire($name);
        assertTrue($lock !== null, 'liberado mesmo com excecao');
        $lock->release();
    } finally {
        Lock::reset();
    }
});

it('Lock::attempt devolve false sem rodar quando ocupado', function () use ($makeLockProvider): void {
    $holder = $makeLockProvider();
    $name = 'busy-' . bin2hex(random_bytes(4));
    $token = $holder->acquire($name, 30);
    Lock::swap($makeLockProvider());
    $ran = false;

    try {
        assertFalse(Lock::attempt($name, function () use (&$ran): void {
            $ran = true;
        }));
        assertFalse($ran);
    } finally {
        $holder->release($name, $token);
        Lock::reset();
    }
});
