# Drivers plugáveis e preparação para Redis (design)

Data: 2026-12-02. Complementa `2026-12-02-filas-cache-agendamento-design.md`. Esta spec **define os contratos e o padrão**. **Status:** os Adapters Redis de cache, fila e lock foram implementados em 2026-12-03 (plano `docs/superpowers/plans/2026-12-03-redis.md`); as diferenças em relação a esta spec estão no fim.

## Intenção

Cache, fila e locks nascem usando o banco (Postgres ou MySQL). Esta spec garante que o Redis possa entrar depois **sem mudar uma linha do código dos projetos**: quem chama `Cache::remember()`, `Queue::push()` ou `Lock::attempt()` continua chamando igual, e a troca é feita no `.env`:

```dotenv
CACHE_DRIVER=database   # database | redis
QUEUE_DRIVER=database   # database | redis
LOCK_DRIVER=database    # database | redis
```

Essas variáveis só são lidas em `config/cache.php`, `config/queue.php` e `config/lock.php` (regra do projeto: `.env` só dentro de `config/`). O código lê `config('cache.driver')`, `config('queue.driver')`, `config('lock.driver')`.

O backend de cada recurso é **independente** do `DB_CONNECTION` e dos outros recursos: um projeto pode usar Postgres para tudo, ou Postgres para a fila e Redis para o cache.

## Padrão adotado: Facade + Manager (Factory) + Adapter (Strategy)

As duas ideias sugeridas (Facade e Adapter) entram, cada uma num papel diferente, e um Manager liga as duas:

```
 código do projeto
        │
        ▼
 Cache::get()  ─────────────►  Facade         API estática estável, igual para todos os backends
        │
        ▼
 CacheManager::store() ─────►  Manager        lê CACHE_DRIVER, cria e guarda a instância (Factory + registro)
        │
        ▼
 CacheStore (interface) ────►  Contrato       o que todo backend precisa saber fazer (Strategy)
   ├── PostgresCacheStore ──►  Adapter        traduz o contrato para SQL do Postgres
   ├── MySqlCacheStore    ──►  Adapter        traduz o contrato para SQL do MySQL
   └── RedisCacheStore    ──►  Adapter        traduz o contrato para comandos Redis
```

- **Facade (`Cache`, `Queue`, `Lock`)**: o único ponto que o código do projeto conhece. É o mesmo estilo estático que o projeto já usa (`Auth`, `RateLimiter`, `Mailer`). A fachada não tem regra: pega o Manager no container (`app(CacheManager::class)`) e repassa.
- **Manager (`CacheManager`, `QueueManager`, `LockManager`)**: Factory com registro. Registrado como `singleton` em `app/bindings.php`. Lê `config('cache.driver')` (nunca o `.env` direto), instancia o driver certo na primeira chamada e guarda a instância. Os testes trocam o driver com `Cache::swap($store)` (que registra uma instância no container) ou injetando o Manager no construtor de quem usa. É o mesmo desenho do `CacheManager` do Laravel.
- **Contrato (interface)**: a Strategy. Define o comportamento, nunca o backend. Nenhum método do contrato recebe `Database`, SQL ou cliente Redis.
- **Adapters**: cada classe adapta um backend ao contrato. O "database" é um Adapter por dialeto (Postgres e MySQL), porque o SQL muda; o Manager escolhe entre eles pelo `Database::connection()->driver()`.

Por que não só Facade: a fachada sozinha acabaria com `if ($driver === 'redis')` dentro dela. Por que não só Adapter: o projeto agora tem container e quem quiser pode pedir `CacheStore` ou `CacheManager` no construtor, mas a fachada continua sendo o caminho curto para views, scripts e código estático, sem obrigar cada classe a declarar a dependência. A combinação mantém a regra que já vale para o `Dialect`: **SQL ou comando de backend só dentro do Adapter**.

Padrões que ficaram de fora, de propósito:
- *Abstract Factory* para criar "famílias" (cache + fila + lock do mesmo backend): os recursos são independentes, então um Manager por recurso é mais simples.
- *Decorator* para cache em camadas (memória do processo na frente do Redis/banco): fácil de somar depois implementando `CacheStore` por cima de outro `CacheStore`, mas YAGNI agora.
- *Repository*: não se aplica, não é acesso a entidade.

## Contratos

### Cache

```php
namespace App\Cache;

interface CacheStore
{
    /** Valor decodificado, ou null se não existe ou expirou. */
    public function get(string $key): mixed;

    /** Sem estado: o valor já chega validado como JSON puro pela fachada. $seconds null = sem expiração. */
    public function put(string $key, string $encodedValue, ?int $seconds): void;

    /** Grava só se não existir ou se estiver expirado. true se gravou. */
    public function add(string $key, string $encodedValue, ?int $seconds): bool;

    /** Atômico. Cria com $by se não existir. Devolve o valor novo. */
    public function increment(string $key, int $by): int;

    public function forget(string $key): bool;

    /** Apaga os expirados e devolve quantos. Backend com expiração nativa devolve 0. */
    public function pruneExpired(): int;
}
```

- A fachada faz `json_encode`/`json_decode`, prefixo (`CACHE_PREFIX`), `remember()` e `pull()`. O Adapter só guarda texto. Assim a regra "sem `unserialize`" vale para todos os backends.
- Redis: `GET`, `SET key value EX n`, `SET key value NX EX n` (o `add`), `INCRBY`, `DEL`. `pruneExpired()` devolve 0.

### Locks

```php
namespace App\Lock;

interface LockProvider
{
    /**
     * Token do dono se conseguiu, null se ocupado.
     * $ttlSeconds: tempo máximo do lock se o processo morrer sem liberar.
     */
    public function acquire(string $name, int $ttlSeconds): ?string;

    /** Libera só se o token ainda for o dono. true se liberou. */
    public function release(string $name, string $token): bool;
}
```

- **Mudança em relação à spec de filas:** o contrato passa a ter TTL e token de dono, porque o Redis precisa dos dois. No banco, o lock é de sessão: o TTL é ignorado (o lock some quando a conexão cai, o que já cobre o processo morto) e o token é gerado e conferido em memória.
- Redis: `SET name token NX PX ttl` e liberação com Lua (`if GET == token then DEL`), para nunca liberar o lock de outro processo.
- `Lock::attempt($name, $fn, ttl: 300)`. O agendador passa o TTL de cada tarefa (padrão 1 hora, ajustável com `->lockFor($seconds)`).

### Fila

```php
namespace App\Queue;

interface QueueDriver
{
    /** Grava o payload (JSON já montado pela fachada) e devolve o id interno. */
    public function push(string $queue, string $payload, int $delaySeconds): string;

    /** Reserva o próximo job da primeira fila com trabalho, na ordem recebida. */
    public function reserve(array $queues, int $retryAfterSeconds): ?ReservedJob;

    /** Job concluído: remove. */
    public function delete(ReservedJob $job): void;

    /** Devolve para a fila disponível daqui a $delaySeconds. */
    public function release(ReservedJob $job, int $delaySeconds): void;

    public function size(string $queue): int;
}

final class ReservedJob
{
    public function __construct(
        public readonly string $id,
        public readonly string $queue,
        public readonly string $payload,     // JSON
        public readonly int $attempts,
        public readonly string $reservation, // opaco: no banco, o id; no Redis, o payload reservado exato
    ) {}
}

interface QueueWaiter
{
    /** Bloqueia até chegar trabalho ou passar o tempo. */
    public function wait(array $queues, int $milliseconds): void;
}
```

- **`failed_jobs` fica sempre no banco**, qualquer que seja o `QUEUE_DRIVER`. Falha precisa ser durável e consultável, e `Queue::fail()` grava ali e chama `delete()` no driver. Por isso `fail`, `failed`, `retry`, `forgetFailed` e `pruneFailed` são da fachada (`FailedJobRepository`), não do contrato.
- O `attempts` vive dentro do payload no Redis (como no Laravel) e na coluna no banco. O worker só lê `ReservedJob::attempts`.
- Waiters: `PostgresListenWaiter` (`LISTEN` + `pgsqlGetNotify`), `PollingWaiter` (MySQL), `RedisWaiter` (bloqueio no próprio `reserve` com `BLMOVE`/`BZPOPMIN`, ou espera curta).
- **Redis, modelo do Laravel:** uma lista por fila (`queues:{nome}`), um sorted set de atrasados (`queues:{nome}:delayed`, score = disponível em) e um de reservados (`queues:{nome}:reserved`, score = expira em). Um script Lua por reserva faz, de forma atômica: mover os atrasados vencidos e os reservados expirados de volta para a lista, tirar o primeiro da lista, incrementar `attempts` no payload e gravar em `reserved`. Redis Streams com `XAUTOCLAIM` foi considerado; fica como alternativa porque exige Redis 6.2+ e ainda precisaria de um sorted set para os atrasados.

### Job enfileirado dentro de transação

No banco, um job criado dentro de `Database::transaction()` só existe depois do commit. No Redis, ele existiria na hora, e o worker poderia rodar antes de os dados estarem gravados. Para os dois backends se comportarem igual:

- `Database` ganha `afterCommit(callable $fn): void`: sem transação aberta, roda na hora; com transação, roda depois do commit da transação mais externa e é descartado no rollback.
- `Queue::push()` sempre passa pelo `afterCommit()` da conexão principal. Para o driver de banco isso não muda nada visível; para o Redis, é o que evita o job "adiantado".

## Configuração

`config/cache.php`, `config/queue.php` e `config/redis.php`, no estilo do `config/database.php`:

```php
// config/redis.php
return [
    'host' => Env::get('REDIS_HOST', '127.0.0.1'),
    'port' => (int) Env::get('REDIS_PORT', '6379'),
    'password' => Env::get('REDIS_PASSWORD', ''),
    'prefix' => Env::get('REDIS_PREFIX', 'app:'),
    'databases' => [
        'cache' => (int) Env::get('REDIS_CACHE_DB', '1'),
        'queue' => (int) Env::get('REDIS_QUEUE_DB', '0'),
        'lock' => (int) Env::get('REDIS_LOCK_DB', '0'),
    ],
];
```

- Cache e fila em **bancos lógicos separados**: um `FLUSHDB` de cache nunca apaga jobs.
- `App\Redis\RedisConnection::for('cache')` devolve a conexão de cada uso, uma por processo, registrada como `singleton` no container.

## Cliente Redis

- **Extensão `phpredis`** (`ext-redis`), não Predis. Segue a regra do projeto: extensão do PHP como o `pdo_pgsql`, sem Composer e sem biblioteca vendorizada.
- `Requirements` e `scripts/doctor.php` listam `redis` como opcional e viram fatais só se algum `*_DRIVER=redis`.
- Dockerfile: `pecl install redis && docker-php-ext-enable redis`; docker-compose ganha `redis:7-alpine` num perfil `redis`, como o `pgsql`.

## Impacto na spec e no plano de filas

Para o Redis entrar depois sem retrabalho, a implementação de filas já deve sair com:
1. Fachadas `Cache`, `Queue`, `Lock` delegando a `CacheManager`, `QueueManager`, `LockManager`, com `CACHE_DRIVER`, `QUEUE_DRIVER` e `LOCK_DRIVER` aceitando só `database` por enquanto (`redis` lança "driver não implementado" com mensagem clara).
2. Os contratos acima, com os Adapters `Postgres*` e `MySql*` implementando-os. Nenhum método de contrato recebe `Database`.
3. `ReservedJob::$reservation` e `FailedJobRepository` separado do driver.
4. `LockProvider` com TTL e token.
5. `Database::afterCommit()` e `Queue::push()` passando por ele.
6. Testes de contrato reutilizáveis: um arquivo por contrato (`scripts/tests/contracts/cache_store_contract.php` etc.) com uma função `cacheStoreContract(callable $makeStore)` que roda os mesmos casos contra qualquer Adapter. O Redis, quando chegar, só chama a mesma função.

## Inspeção (monitoramento)

Cada backend também implementa os contratos de leitura `QueueInspector`, `CacheInspector` e `LockInspector`, definidos em `2026-12-02-monitoramento-cli-design.md`. Eles ficam separados dos contratos acima para o worker não depender de estatística e o monitor não depender de reserva.

## Não-objetivos

- Implementar os Adapters Redis nesta entrega.
- Busca no Redis (RediSearch); a busca continua só no banco.
- Sessão PHP no Redis.
- Redis Cluster ou Sentinel.
- Pub/sub e broadcasting.

## Decisões do Claude (confira ao ler)

- Facade + Manager + Adapter, em vez de só Facade ou só Adapter (motivo na seção do padrão).
- Backend escolhido por recurso (`CACHE_DRIVER`, `QUEUE_DRIVER`, `LOCK_DRIVER`), independente do `DB_CONNECTION`.
- `phpredis` em vez de Predis.
- `failed_jobs` sempre no banco.
- Fila Redis no modelo de listas + sorted sets do Laravel; Streams como alternativa.
- `Queue::push()` sempre depois do commit.
- Lock com TTL e token no contrato, ignorados pelo Adapter de banco.

## Diferenças na implementação (2026-12-03)

- `CacheStore::get()` devolve o texto gravado (`?string`), não o valor decodificado: o JSON é da fachada, já que o `put()` recebe texto.
- `QueueWaiter` ganhou `reset()` (o worker avisa que processou um job; o polling do MySQL volta a ser rápido).
- O `RedisQueueWaiter` usa `BLPOP` em listas `queues:<fila>:notify` alimentadas pelo `push`, em vez de `BLMOVE`/`BZPOPMIN` na própria fila: a reserva continua toda no Lua, e o waiter só acorda o worker. O timeout é inteiro (mínimo 1 s), porque o phpredis recusa fração em várias versões.
- `RedisConnection::make()` abre conexão nova (a do waiter); `for()` reaproveita uma por uso.
