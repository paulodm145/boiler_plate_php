<?php

namespace App\Queue;

use App\Redis\RedisConnection;
use JsonException;

/**
 * Fila no Redis, no modelo do Laravel:
 *
 * - queues:<fila>            lista dos jobs disponiveis (ordem de chegada);
 * - queues:<fila>:delayed    sorted set dos atrasados, score = disponivel em;
 * - queues:<fila>:reserved   sorted set dos reservados, score = reserva vence em;
 * - queues:<fila>:notify     lista de no maximo 1 item que acorda o RedisQueueWaiter.
 *
 * Cada job e um envelope JSON {"id", "attempts", "payload"}; o payload da
 * fachada vai dentro como texto. A reserva e um script Lua atomico: devolve
 * para a lista os atrasados vencidos e as reservas vencidas (worker morto),
 * tira o primeiro da lista, soma 1 em attempts e guarda em reserved. O
 * envelope reservado exato e o `reservation` do ReservedJob.
 */
final class RedisQueueDriver implements QueueDriver
{
    private const RESERVE = <<<'LUA'
local function migrate(from, to, now)
    local items = redis.call('zrangebyscore', from, '-inf', now)
    if #items > 0 then
        redis.call('zremrangebyrank', from, 0, #items - 1)
        for i = 1, #items, 100 do
            redis.call('rpush', to, unpack(items, i, math.min(i + 99, #items)))
        end
    end
end

migrate(KEYS[2], KEYS[1], ARGV[1])
migrate(KEYS[3], KEYS[1], ARGV[1])

local job = redis.call('lpop', KEYS[1])
if not job then
    return false
end

local envelope = cjson.decode(job)
envelope['attempts'] = envelope['attempts'] + 1
local reserved = cjson.encode(envelope)
redis.call('zadd', KEYS[3], ARGV[2], reserved)

return reserved
LUA;

    private const RELEASE = <<<'LUA'
if redis.call('zrem', KEYS[3], ARGV[1]) == 0 then
    return 0
end

if tonumber(ARGV[3]) > 0 then
    redis.call('zadd', KEYS[2], ARGV[2], ARGV[1])
else
    redis.call('rpush', KEYS[1], ARGV[1])
    redis.call('lpush', KEYS[4], '1')
    redis.call('ltrim', KEYS[4], 0, 0)
end

return 1
LUA;

    public function __construct(private readonly RedisConnection $redis)
    {
    }

    public function connection(): RedisConnection
    {
        return $this->redis;
    }

    public function push(string $queue, string $payload, int $delaySeconds): string
    {
        $id = bin2hex(random_bytes(16));
        $envelope = json_encode(['id' => $id, 'attempts' => 0, 'payload' => $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $client = $this->redis->client();

        if ($delaySeconds > 0) {
            $client->zAdd($this->key($queue, 'delayed'), time() + $delaySeconds, $envelope);

            return $id;
        }

        $client->multi()
            ->rPush($this->key($queue), $envelope)
            ->lPush($this->key($queue, 'notify'), '1')
            ->lTrim($this->key($queue, 'notify'), 0, 0)
            ->exec();

        return $id;
    }

    public function reserve(array $queues, int $retryAfterSeconds): ?ReservedJob
    {
        $now = time();

        foreach ($queues as $queue) {
            $queue = (string) $queue;
            $reserved = $this->redis->client()->eval(
                self::RESERVE,
                [$this->key($queue), $this->key($queue, 'delayed'), $this->key($queue, 'reserved'), (string) $now, (string) ($now + $retryAfterSeconds)],
                3
            );

            if (is_string($reserved)) {
                try {
                    $envelope = json_decode($reserved, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    // Envelope corrompido: devolve como payload invalido, que o worker manda para failed_jobs.
                    return new ReservedJob('', $queue, $reserved, 1, $reserved);
                }

                return new ReservedJob(
                    (string) ($envelope['id'] ?? ''),
                    $queue,
                    (string) ($envelope['payload'] ?? ''),
                    (int) ($envelope['attempts'] ?? 1),
                    $reserved
                );
            }
        }

        return null;
    }

    public function delete(ReservedJob $job): void
    {
        $this->redis->client()->zRem($this->key($job->queue, 'reserved'), $job->reservation);
    }

    public function release(ReservedJob $job, int $delaySeconds): void
    {
        $delay = max(0, $delaySeconds);

        $this->redis->client()->eval(
            self::RELEASE,
            [
                $this->key($job->queue),
                $this->key($job->queue, 'delayed'),
                $this->key($job->queue, 'reserved'),
                $this->key($job->queue, 'notify'),
                $job->reservation,
                (string) (time() + $delay),
                (string) $delay,
            ],
            4
        );
    }

    public function size(string $queue): int
    {
        $client = $this->redis->client();

        return (int) $client->lLen($this->key($queue))
            + (int) $client->zCard($this->key($queue, 'delayed'))
            + (int) $client->zCard($this->key($queue, 'reserved'));
    }

    private function key(string $queue, string $suffix = ''): string
    {
        return $this->redis->key('queues:' . $queue . ($suffix === '' ? '' : ':' . $suffix));
    }
}
