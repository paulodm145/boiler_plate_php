<?php

namespace App\Cache;

use App\Core\Config;
use App\Helpers\Json;

/**
 * Fachada do cache:
 *
 *     Cache::remember('dashboard:totais', 600, fn () => $repo->totals());
 *     Cache::put('chave', ['a' => 1], 60);     // TTL em segundos; null = sem expiracao
 *     Cache::get('chave', $padrao);
 *
 * Valores em JSON: so escalares e arrays (objeto lanca InvalidArgumentException).
 * Prefixo de config('cache.prefix'). Backend do CacheManager (config('cache.driver')).
 */
final class Cache
{
    private static ?CacheManager $manager = null;

    private function __construct()
    {
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $raw = self::store()->get(self::key($key));

        return $raw === null ? $default : Json::decode($raw);
    }

    /** TTL zero ou negativo apaga a chave. */
    public static function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $encoded = Json::encode($value);

        if ($seconds !== null && $seconds <= 0) {
            self::store()->forget(self::key($key));

            return;
        }

        self::store()->put(self::key($key), $encoded, $seconds);
    }

    public static function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        return self::store()->add(self::key($key), Json::encode($value), $seconds);
    }

    public static function remember(string $key, ?int $seconds, callable $fn): mixed
    {
        $raw = self::store()->get(self::key($key));

        if ($raw !== null) {
            return Json::decode($raw);
        }

        $value = $fn();
        self::put($key, $value, $seconds);

        return $value;
    }

    public static function increment(string $key, int $by = 1): int
    {
        return self::store()->increment(self::key($key), $by);
    }

    public static function forget(string $key): bool
    {
        return self::store()->forget(self::key($key));
    }

    public static function pull(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, $default);
        self::forget($key);

        return $value;
    }

    public static function pruneExpired(): int
    {
        return self::store()->pruneExpired();
    }

    /** Usa este store ate o reset() (testes). */
    public static function swap(CacheStore $store): void
    {
        $manager = new CacheManager();
        $manager->setStore($store);
        self::$manager = $manager;
    }

    public static function reset(): void
    {
        self::$manager = null;
    }

    private static function store(): CacheStore
    {
        return (self::$manager ??= app(CacheManager::class))->store();
    }

    private static function key(string $key): string
    {
        return (string) Config::get('cache.prefix', '') . $key;
    }
}
