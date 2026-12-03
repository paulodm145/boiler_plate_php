<?php

namespace App\Redis;

use App\Core\Config;
use InvalidArgumentException;
use Redis;
use RuntimeException;

/**
 * Conexao phpredis de um uso (cache, queue, lock), no banco logico do uso e
 * com o prefixo de config('redis.prefix'). Os Adapters montam as chaves com
 * key(), inclusive as que vao para scripts Lua.
 *
 *     $redis = RedisConnection::for('cache');   // uma por processo e uso
 *     $redis->client()->get($redis->key('x'));
 */
final class RedisConnection
{
    private const USES = ['cache', 'queue', 'lock'];

    /** @var array<string, self> */
    private static array $connections = [];

    public function __construct(private readonly Redis $client, private readonly string $prefix = '')
    {
    }

    /** Conexao compartilhada do uso no processo. */
    public static function for(string $use): self
    {
        return self::$connections[$use] ??= self::make($use);
    }

    /** Conexao nova do uso (o waiter da fila precisa de uma so dele para o BLPOP). */
    public static function make(string $use): self
    {
        if (!in_array($use, self::USES, true)) {
            throw new InvalidArgumentException('Uso de Redis desconhecido: "' . $use . '" (use ' . implode(', ', self::USES) . ').');
        }

        if (!extension_loaded('redis')) {
            throw new RuntimeException('A extensao phpredis (redis) e necessaria para usar o driver redis.');
        }

        $config = (array) Config::get('redis', []);
        $client = new Redis();
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (int) ($config['port'] ?? 6379);

        try {
            $client->connect($host, $port, (float) ($config['timeout'] ?? 2.0));

            if ((string) ($config['password'] ?? '') !== '') {
                $client->auth((string) $config['password']);
            }

            $client->select((int) ($config['databases'][$use] ?? 0));
        } catch (\RedisException $exception) {
            // Sem host/porta/senha na mensagem que pode chegar a tela.
            throw new RuntimeException('Nao foi possivel conectar ao Redis (uso ' . $use . '): ' . $exception->getMessage(), 0, $exception);
        }

        return new self($client, (string) ($config['prefix'] ?? ''));
    }

    /** Esquece as conexoes compartilhadas (testes, troca de config). */
    public static function forgetAll(): void
    {
        self::$connections = [];
    }

    public function client(): Redis
    {
        return $this->client;
    }

    public function key(string $name): string
    {
        return $this->prefix . $name;
    }
}
