<?php

declare(strict_types=1);

use App\Cache\Cache;
use App\Cache\CacheManager;
use App\Cache\RedisCacheStore;
use App\Core\Config;
use App\Queue\Queue;
use App\Redis\RedisConnection;

echo "\nRedis\n";

if (!redisTestAvailable()) {
    echo "  (pulado: sem ext-redis ou sem Redis em TEST_REDIS_HOST)\n";

    return;
}

cacheStoreContract(
    'Cache (redis)',
    fn () => new RedisCacheStore(testRedisConnection()),
    function (RedisCacheStore $store, string $key): void {
        // Vencida = some do Redis; o EXPIRE no passado apaga a chave na hora.
        $store->connection()->client()->expire($store->connection()->key($key), -1);
    },
    true
);

it('Redis: RedisConnection aplica o prefixo nas chaves', function (): void {
    $connection = testRedisConnection();
    (new RedisCacheStore($connection))->put('a', '1', null);

    assertSame('1', $connection->client()->get('test:a'));
    assertSame(false, $connection->client()->get('a'));
});

it('Redis: put com TTL grava a expiracao no Redis', function (): void {
    $connection = testRedisConnection();
    (new RedisCacheStore($connection))->put('a', '1', 60);
    $ttl = $connection->client()->ttl('test:a');

    assertTrue($ttl > 50 && $ttl <= 60, 'ttl ' . $ttl);
});

it('Redis: Cache pela fachada com prefixo do cache e tipos', function (): void {
    Cache::swap(new RedisCacheStore(testRedisConnection()));

    try {
        Config::set('cache.prefix', 'app1:');
        Cache::put('arr', ['a' => [1, 2]], 60);
        assertSame(['a' => [1, 2]], Cache::get('arr'));
        assertSame(3, Cache::increment('n', 3));
        assertSame(0, Cache::pruneExpired());
    } finally {
        Config::reset('cache');
        Cache::reset();
    }
});

it('Redis: CacheManager cria o RedisCacheStore com CACHE_DRIVER=redis', function (): void {
    try {
        Config::set('cache.driver', 'redis');
        Config::set('redis.host', getenv('TEST_REDIS_HOST') ?: '127.0.0.1');
        Config::set('redis.databases.cache', (int) (getenv('TEST_REDIS_DB') ?: 15));
        RedisConnection::forgetAll();

        $store = (new CacheManager())->store();
        assertSame(RedisCacheStore::class, get_class($store));
        $store->put('via-manager', '1', 10);
        assertSame('1', $store->get('via-manager'));
    } finally {
        RedisConnection::forgetAll();
        Config::reset('redis');
        Config::reset('cache');
    }
});

it('Redis: cache e fila usam bancos logicos diferentes', function (): void {
    try {
        Config::set('redis.host', getenv('TEST_REDIS_HOST') ?: '127.0.0.1');
        Config::set('redis.databases.cache', 14);
        Config::set('redis.databases.queue', 15);
        RedisConnection::forgetAll();

        $cache = RedisConnection::for('cache');
        $queue = RedisConnection::for('queue');
        $cache->client()->set($cache->key('mesma'), 'cache');
        $queue->client()->set($queue->key('mesma'), 'fila');

        assertSame('cache', $cache->client()->get($cache->key('mesma')));
        assertSame('fila', $queue->client()->get($queue->key('mesma')));
        assertTrue($cache === RedisConnection::for('cache'), 'uma conexao por uso, reaproveitada');
        assertTrue($cache !== RedisConnection::make('cache'), 'make abre uma nova');
        $cache->client()->del($cache->key('mesma'));
    } finally {
        RedisConnection::forgetAll();
        Config::reset('redis');
    }
});

it('Redis: uso desconhecido da erro claro', function (): void {
    assertThrows(fn () => RedisConnection::for('sessao'));
});

lockProviderContract('Lock (redis)', fn () => new App\Lock\RedisLockProvider(testRedisConnection(false)));

it('Redis: o TTL vence e libera o lock de um processo que morreu', function (): void {
    $dead = new App\Lock\RedisLockProvider(testRedisConnection());
    $other = new App\Lock\RedisLockProvider(testRedisConnection(false));

    assertTrue(is_string($dead->acquire('ttl-curto', 1)));
    assertSame(null, $other->acquire('ttl-curto', 30));
    usleep(1_200_000);
    assertTrue(is_string($other->acquire('ttl-curto', 30)), 'livre depois do TTL');
});

it('Redis: release depois do TTL nao apaga o lock de quem pegou depois', function (): void {
    $slow = new App\Lock\RedisLockProvider(testRedisConnection());
    $other = new App\Lock\RedisLockProvider(testRedisConnection(false));

    $token = $slow->acquire('ttl-reuso', 1);
    usleep(1_200_000);
    $otherToken = $other->acquire('ttl-reuso', 30);

    assertFalse($slow->release('ttl-reuso', $token), 'o lock ja e do outro');
    assertSame(null, $slow->acquire('ttl-reuso', 30), 'continua com o outro');
    assertTrue($other->release('ttl-reuso', $otherToken));
});

it('Redis: LockManager cria o RedisLockProvider com LOCK_DRIVER=redis', function (): void {
    try {
        Config::set('lock.driver', 'redis');
        Config::set('redis.host', getenv('TEST_REDIS_HOST') ?: '127.0.0.1');
        Config::set('redis.databases.lock', (int) (getenv('TEST_REDIS_DB') ?: 15));
        RedisConnection::forgetAll();

        assertSame(App\Lock\RedisLockProvider::class, get_class((new App\Lock\LockManager())->provider()));
    } finally {
        RedisConnection::forgetAll();
        Config::reset('redis');
        Config::reset('lock');
    }
});

queueDriverContract(
    'Queue (redis)',
    fn () => new App\Queue\RedisQueueDriver(testRedisConnection()),
    fn ($first) => new App\Queue\RedisQueueDriver(testRedisConnection(false)),
    // Sem transacao no Redis: a reserva ja e atomica (Lua).
    fn ($driver, callable $fn) => $fn(),
    function (App\Queue\RedisQueueDriver $driver, string $id, int $seconds): void {
        $client = $driver->connection()->client();
        $key = $driver->connection()->key('queues:default:reserved');

        foreach ($client->zRange($key, 0, -1) as $member) {
            if (json_decode($member, true)['id'] === $id) {
                // Reservado ha $seconds com retry_after 90: venceu ha $seconds - 90.
                $client->zAdd($key, time() + 90 - $seconds, $member);
            }
        }
    }
);

it('Redis: o payload volta byte a byte, com acento, barra e aspas', function (): void {
    $driver = new App\Queue\RedisQueueDriver(testRedisConnection());
    $payload = json_encode(['uuid' => 'u', 'job' => 'App\\Jobs\\X', 'data' => ['t' => "ação/\"x\"\\n"]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $driver->push('default', $payload, 0);

    assertSame($payload, $driver->reserve(['default'], 90)->payload);
});

it('Redis: fila no Redis com failed_jobs no banco (fail, retry)', function (): void {
    $db = queueTestDatabase();
    Queue::swap(new App\Queue\RedisQueueDriver(testRedisConnection()), new App\Queue\FailedJobRepository($db));

    try {
        $uuid = Queue::push(new QueueTestJob(['n' => 1]));
        Queue::fail(Queue::reserve(['default']), new RuntimeException('falhou no Redis'));

        assertSame(0, Queue::size());
        assertSame($uuid, Queue::failed()[0]['uuid']);
        assertSame(1, Queue::retry('all'));
        assertSame(1, Queue::size());
        assertSame(1, Queue::reserve(['default'])->attempts);
    } finally {
        Queue::reset();
    }
});

it('Redis: o worker processa job do Redis e o backoff vai para o sorted set de atrasados', function (): void {
    $db = workerTestSetup();
    $connection = testRedisConnection();
    Queue::swap(new App\Queue\RedisQueueDriver($connection), new App\Queue\FailedJobRepository($db));

    try {
        Queue::push(new QueueTestJob(['n' => 1]));
        Queue::push(new QueueTestJob(['fail' => true]));
        $worker = workerFor();

        assertSame('processed', $worker->runNextJob());
        assertSame([['n' => 1]], QueueTestJob::$handled);
        assertSame('released', $worker->runNextJob());
        assertSame(1, $connection->client()->zCard($connection->key('queues:default:delayed')));
        assertSame(null, $worker->runNextJob(), 'atrasado ainda nao disponivel');
    } finally {
        workerTestTeardown();
    }
});

it('Redis: push dentro de transacao do banco so chega ao Redis no commit', function (): void {
    $db = App\Database\Database::shared();
    Queue::swap(new App\Queue\RedisQueueDriver(testRedisConnection()), new App\Queue\FailedJobRepository(queueTestDatabase()));

    try {
        try {
            $db->transaction(function (): void {
                Queue::push(new QueueTestJob());
                throw new RuntimeException('desfaz');
            });
        } catch (RuntimeException $ignored) {
        }
        assertSame(0, Queue::size());

        $db->transaction(function (): void {
            Queue::push(new QueueTestJob());
            assertSame(0, Queue::size(), 'dentro da transacao ainda nao');
        });
        assertSame(1, Queue::size());
    } finally {
        Queue::reset();
    }
});

it('Redis: o waiter acorda com o push (BLPOP) e espera o tempo quando nao ha nada', function (): void {
    $waiter = new App\Queue\RedisQueueWaiter(testRedisConnection());
    $driver = new App\Queue\RedisQueueDriver(testRedisConnection(false));

    $start = microtime(true);
    $waiter->wait(['default'], 300);
    $idle = microtime(true) - $start;
    assertTrue($idle >= 0.9 && $idle < 2.0, 'esperou o timeout (minimo 1 s): ' . round($idle, 2));

    $driver->push('emails', '"x"', 0);
    $start = microtime(true);
    $waiter->wait(['default', 'emails'], 5000);
    assertTrue(microtime(true) - $start < 0.5, 'acordou na hora com o push');
});

it('Redis: QueueManager cria driver e waiter Redis com QUEUE_DRIVER=redis', function (): void {
    try {
        Config::set('queue.driver', 'redis');
        Config::set('redis.host', getenv('TEST_REDIS_HOST') ?: '127.0.0.1');
        Config::set('redis.databases.queue', (int) (getenv('TEST_REDIS_DB') ?: 15));
        RedisConnection::forgetAll();
        $manager = new App\Queue\QueueManager();

        assertSame(App\Queue\RedisQueueDriver::class, get_class($manager->driver()));
        assertSame(App\Queue\RedisQueueWaiter::class, get_class($manager->waiter()));
    } finally {
        RedisConnection::forgetAll();
        Config::reset('redis');
        Config::reset('queue');
    }
});
