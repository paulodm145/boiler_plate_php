<?php

namespace App\Lock;

/**
 * Fachada de locks distribuidos:
 *
 *     Lock::attempt('relatorio-mensal', fn () => ...);   // true se rodou, false se ocupado
 *     $lock = Lock::acquire('importacao');                // null se ocupado
 *     ...
 *     $lock->release();
 *
 * O backend vem do LockManager (config('lock.driver')), pego no container.
 */
final class Lock
{
    private static ?LockManager $manager = null;

    private function __construct()
    {
    }

    public static function acquire(string $name, int $ttlSeconds = 300): ?AcquiredLock
    {
        $provider = self::manager()->provider();
        $token = $provider->acquire($name, $ttlSeconds);

        return $token === null ? null : new AcquiredLock($provider, $name, $token);
    }

    /** Roda $fn com o lock; devolve false sem rodar se outro processo o tem. Libera mesmo se $fn lancar. */
    public static function attempt(string $name, callable $fn, int $ttlSeconds = 300): bool
    {
        $lock = self::acquire($name, $ttlSeconds);

        if ($lock === null) {
            return false;
        }

        try {
            $fn();
        } finally {
            $lock->release();
        }

        return true;
    }

    /** Usa este provider ate o reset() (testes). */
    public static function swap(LockProvider $provider): void
    {
        $manager = new LockManager();
        $manager->setProvider($provider);
        self::$manager = $manager;
    }

    public static function reset(): void
    {
        self::$manager = null;
    }

    private static function manager(): LockManager
    {
        return self::$manager ??= app(LockManager::class);
    }
}
