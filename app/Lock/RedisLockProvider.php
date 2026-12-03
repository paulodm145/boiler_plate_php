<?php

namespace App\Lock;

use App\Redis\RedisConnection;

/**
 * Lock no Redis: SET lock:<nome> <token> NX PX <ttl>. O TTL vale de verdade:
 * processo que morre segurando o lock libera quando ele vence. A liberacao e
 * um script Lua que so apaga se o token ainda for o dono, para nunca liberar
 * o lock de quem pegou depois do TTL. Nao reentrante (o SET NX recusa).
 */
final class RedisLockProvider implements LockProvider
{
    private const RELEASE = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    public function __construct(private readonly RedisConnection $redis)
    {
    }

    public function acquire(string $name, int $ttlSeconds): ?string
    {
        $token = bin2hex(random_bytes(16));
        $acquired = $this->redis->client()->set($this->key($name), $token, ['NX', 'PX' => max(1, $ttlSeconds) * 1000]);

        return $acquired === true ? $token : null;
    }

    public function release(string $name, string $token): bool
    {
        return (int) $this->redis->client()->eval(self::RELEASE, [$this->key($name), $token], 1) === 1;
    }

    private function key(string $name): string
    {
        return $this->redis->key('lock:' . $name);
    }
}
