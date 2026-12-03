<?php

namespace App\Cache;

use App\Redis\RedisConnection;

/** Cache no Redis: GET, SET EX, SET NX EX, INCRBY, DEL. O Redis expira as chaves sozinho. */
final class RedisCacheStore implements CacheStore
{
    public function __construct(private readonly RedisConnection $redis)
    {
    }

    public function connection(): RedisConnection
    {
        return $this->redis;
    }

    public function get(string $key): ?string
    {
        $value = $this->redis->client()->get($this->redis->key($key));

        return $value === false ? null : (string) $value;
    }

    public function put(string $key, string $encodedValue, ?int $seconds): void
    {
        $options = $seconds === null ? [] : ['EX' => max(1, $seconds)];
        $this->redis->client()->set($this->redis->key($key), $encodedValue, $options);
    }

    public function add(string $key, string $encodedValue, ?int $seconds): bool
    {
        $options = $seconds === null ? ['NX'] : ['NX', 'EX' => max(1, $seconds)];

        return $this->redis->client()->set($this->redis->key($key), $encodedValue, $options) === true;
    }

    public function increment(string $key, int $by): int
    {
        return (int) $this->redis->client()->incrBy($this->redis->key($key), $by);
    }

    public function forget(string $key): bool
    {
        return (int) $this->redis->client()->del($this->redis->key($key)) > 0;
    }

    public function pruneExpired(): int
    {
        return 0;
    }
}
