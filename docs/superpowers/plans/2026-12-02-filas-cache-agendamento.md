# Filas, cache, locks, agendamento e busca no banco, plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** fila de jobs com workers, cache, locks, agendador e busca textual usando só o banco escolhido na instalação, com a implementação de cada driver aproveitando os recursos nativos (Postgres: `UNLOGGED`, `SKIP LOCKED` + `RETURNING`, `LISTEN`/`NOTIFY`, advisory locks, `tsvector`; MySQL: InnoDB, `SKIP LOCKED`, polling, `GET_LOCK`, `FULLTEXT`).

**Architecture:**
- Um namespace por área (`App\Lock`, `App\Cache`, `App\Queue`, `App\Scheduling`, `App\Search`). Cache, fila e lock seguem **Facade + Manager + Adapter**: fachada estática → Manager (lê `*_DRIVER`, cria e guarda o Adapter) → contrato (`CacheStore`, `QueueDriver`, `QueueWaiter`, `LockProvider`) → Adapters `Postgres*`/`MySql*`, escolhidos por `Database::connection()->driver()`.
- `*_DRIVER` aceita só `database` nesta entrega; `redis` lança `RuntimeException('Driver redis ainda nao implementado para <recurso>.')`.
- Managers registrados como `singleton` em `app/bindings.php`; fachadas resolvem com `app(XManager::class)`. Testes trocam o Adapter com `Cache::swap()`, `Queue::swap()`, `Lock::swap()` (registram instância no container) e voltam com `::reset()`.
- **Config:** `.env` só em `config/*.php` (`cache.php`, `queue.php`, `lock.php`, `monitoring.php`); o código lê `config()`. O `env_usage_test.php` já barra o contrário.
- Casos de teste de cada contrato ficam em `scripts/tests/contracts/` como funções reutilizáveis (`cacheStoreContract(callable $make)`), chamadas para cada Adapter. O Redis vai reaproveitar.
- Migrations em pares `.mysql.sql`/`.pgsql.sql` (006 a 009).
- Processos de longa duração em `scripts/` (um arquivo por comando, como `migrate.php`). O loop do worker e do agendador fica fora das classes testáveis.

**Tech Stack:** PHP 8.2 (`pcntl`, `posix`, `pdo_mysql`, `pdo_pgsql`), MySQL 8.0.1+ / MariaDB 10.6+, PostgreSQL 13+ (dev 16) com `unaccent` e `pg_trgm`, Docker Compose, Supervisor/systemd e cron em produção.

**Spec:** `docs/superpowers/specs/2026-12-02-filas-cache-agendamento-design.md` e `docs/superpowers/specs/2026-12-02-drivers-e-redis-design.md` (contratos; vale esta quando divergirem)

## Global Constraints

- PHP 8.2. Sem Composer e sem dependência nova. Sintaxe: `docker run --rm -v "$(pwd):/app" -w /app php:8.2-cli php -l <arquivo>`.
- Identificadores em ASCII e em inglês. Acento só em texto para o usuário e nos docs.
- SQL de banco sempre pelo `dialect()` quando ele já cobre o caso (`upsert`, `utcNow`, `quoteIdentifier`). SQL específico fica na classe do driver, nunca espalhado em `if ($driver === ...)` fora dela.
- Prepares nativos: um placeholder por ocorrência no MySQL (ver `RateLimiter::hit()`), `LIMIT` dentro da string.
- **Nunca `unserialize()`** de dado vindo do banco. Cache e payload de job são JSON (`JSON_THROW_ON_ERROR`).
- Tempos em `TIMESTAMP(0)` UTC, gravados com `gmdate('Y-m-d H:i:s', ...)` ou `dialect()->utcNow()`.
- O worker nunca segura transação aberta enquanto o job roda.
- Testes desta entrega **rodam nos dois bancos** antes de cada commit das Tasks 1 a 7 (comando abaixo). Nunca duas suítes ao mesmo tempo no mesmo banco de teste.
- Commits atômicos e semânticos, com o verbo no infinitivo, terminando com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

Rodar a suíte nos dois bancos:

```bash
docker compose --profile pgsql up -d
docker compose exec --user www-data app php scripts/test_install.php
docker compose exec -e TEST_DB_CONNECTION=pgsql -e TEST_DB_HOST=pgsql -e TEST_DB_PORT=5432 \
  -e TEST_DB_USERNAME=user -e TEST_DB_PASSWORD=password --user www-data app php scripts/test_install.php
```

## Decisões deste plano (além das do design)

- **Fixtures dos testes novos usam as migrations reais** (`006` a `009`) em vez de DDL MySQL traduzido por `mysqlToPgsql()`: o DDL dessas tabelas é justamente o que muda entre os bancos (`UNLOGGED`, trigger, índice parcial). Um helper `runMigrationFixture(Database $db, string $logicalName)` lê o arquivo do driver certo e executa.
- **`Lock` guarda os locks abertos por processo** (`array<string, Database>`), para `release()` usar a mesma conexão que adquiriu (advisory lock e `GET_LOCK` são por sessão).
- **Claim do MySQL em duas instruções numa transação** (`SELECT ... FOR UPDATE SKIP LOCKED` e `UPDATE ... WHERE id = :id`); o MySQL não aceita subquery da mesma tabela no `UPDATE`.
- **`pgsqlGetNotify` numa conexão aberta por `Connector::connect()` com a config da conexão principal**, criada só pelo worker. Ela nunca entra no registro do `Database`.
- **Parser de cron próprio** (`CronExpression`), com 5 campos, sem nomes de mês/dia (`JAN`, `MON`). Nomes ficam como não-objetivo.
- **`scripts/` ganha um bootstrap comum** (`scripts/bootstrap.php`) com autoloader, `functions.php`, `.env`, `ErrorHandler` e os registros de `app/bindings.php` no container, copiado do `migrate.php`, para os 9 scripts novos não repetirem 15 linhas. O `migrate.php` passa a usá-lo também.

## Review Focus

1. **Dois workers, um job:** com duas conexões, a segunda nunca reserva o job que a primeira reservou e ainda não terminou. Teste na Task 3.
2. **Worker morto no meio do job:** o job volta a ficar disponível depois de `QUEUE_RETRY_AFTER`, com `attempts` já incrementado, e vai para `failed_jobs` quando estourar `tries`. Teste na Task 3.
3. **Payload adulterado no banco** (`"job": "App\\Core\\Auth"` ou classe inexistente): o worker não instancia, move o job para `failed_jobs` com a causa e segue. Teste na Task 4.
4. **Job enfileirado dentro de `Database::transaction()` que faz rollback:** não existe job e o worker não é acordado. Teste na Task 3 (Postgres).
5. **Termo de busca com operadores** (`"a & b | !c"`, `+x -y "z"`, `:*`, string só de símbolos): não quebra a consulta, não vira operador e termo vazio devolve `null`. Teste na Task 7.
6. **Tarefa agendada lenta:** a execução do minuto seguinte não roda a mesma tarefa em paralelo. Teste na Task 5.
7. **Cache com objeto:** `Cache::put('x', new stdClass())` lança `InvalidArgumentException` e nada é gravado. Teste na Task 2.

---

### Task 1: `App\Lock` e bootstrap dos scripts

**Files:**
- Create: `app/Lock/Lock.php`, `app/Lock/AcquiredLock.php`, `app/Lock/LockManager.php`, `app/Lock/LockProvider.php`, `app/Lock/PostgresLockProvider.php`, `app/Lock/MySqlLockProvider.php`, `scripts/bootstrap.php`, `scripts/tests/contracts/lock_provider_contract.php`
- Modify: `scripts/migrate.php` (usar o bootstrap)
- Test: `scripts/tests/lock_test.php`

**Interfaces:**
- `Lock::acquire(string $name, int $ttlSeconds = 300): ?AcquiredLock`, `Lock::attempt(string $name, callable $fn, int $ttlSeconds = 300): bool`, `Lock::swap(LockProvider $p)`, `Lock::reset()`
- `AcquiredLock::release(): void` (idempotente), `AcquiredLock::name(): string`
- `LockManager::provider(): LockProvider` (lê `LOCK_DRIVER`, padrão `database`)
- `LockProvider::acquire(string $name, int $ttlSeconds): ?string` (token), `LockProvider::release(string $name, string $token): bool`; Adapters `PostgresLockProvider` e `MySqlLockProvider` recebem a `Database` no construtor e ignoram o TTL
- Nome normalizado: Postgres `hashtextextended(:name, 0)`; MySQL `strlen > 64` vira `'lock:' . sha1($name)`.

- [x] **Step 1: Write the failing tests:**
  - `it('acquire devolve lock e segunda conexao nao consegue o mesmo nome')`: duas instâncias de `Database` (duas conexões reais com a config de teste); `Lock::setConnection($a)` adquire; com `$b`, `acquire` do mesmo nome devolve `null`.
  - `it('release libera para outra conexao')`.
  - `it('attempt libera mesmo quando o callback lanca')`: callback lança `RuntimeException`; a exceção sobe e um novo `acquire` funciona.
  - `it('attempt devolve false sem rodar o callback quando ocupado')`.
  - `it('nome longo funciona no mysql')`: nome com 120 caracteres.
- [x] **Step 2: Run nos dois bancos e ver falhar** (`Class "App\Lock\Lock" not found`).
- [x] **Step 3: Implement.** `attempt` usa `try/finally`. `release` de lock já liberado não faz nada.
- [x] **Step 4: Criar `scripts/bootstrap.php`** e trocar o topo de `scripts/migrate.php` por `require __DIR__ . '/bootstrap.php';`. Conferir que `php scripts/migrate.php` continua igual.
- [x] **Step 5: Run nos dois bancos, tudo verde.**
- [x] **Step 6: Commit** `feat(lock): adicionar locks por sessao no Postgres e no MySQL`.

### Task 2: `App\Cache` (migration 006)

**Files:**
- Create: `database/migrations/006_create_cache_table.mysql.sql`, `006_create_cache_table.pgsql.sql`, `app/Cache/Cache.php`, `app/Cache/CacheManager.php`, `app/Cache/CacheStore.php`, `scripts/tests/contracts/cache_store_contract.php`, `app/Cache/PostgresCacheStore.php`, `app/Cache/MySqlCacheStore.php`
- Modify: `scripts/test_install.php` (helper `runMigrationFixture()`), `.env.example` (`CACHE_PREFIX=`)
- Test: `scripts/tests/cache_test.php`

**Interfaces:**
- `Cache::get(string $key, mixed $default = null): mixed`, `put(string $key, mixed $value, ?int $seconds = null): void`, `add(string $key, mixed $value, ?int $seconds = null): bool`, `remember(string $key, ?int $seconds, callable $fn): mixed`, `increment(string $key, int $by = 1): int`, `forget(string $key): void`, `pull(string $key, mixed $default = null): mixed`, `pruneExpired(): int`, `swap(CacheStore $s)`, `reset()`
- `CacheStore` exatamente como na spec de drivers (`get`, `put`, `add`, `increment`, `forget`, `pruneExpired`, com o valor já em JSON). JSON, prefixo, `remember` e `pull` ficam na fachada.

DDL:
```sql
-- 006_create_cache_table.pgsql.sql
CREATE UNLOGGED TABLE cache (
    cache_key VARCHAR(191) PRIMARY KEY,
    value TEXT NOT NULL,
    expires_at TIMESTAMP(0) NULL
);
CREATE INDEX cache_expires_at_index ON cache (expires_at);
```
```sql
-- 006_create_cache_table.mysql.sql
CREATE TABLE cache (
    cache_key VARCHAR(191) NOT NULL PRIMARY KEY,
    value MEDIUMTEXT NOT NULL,
    expires_at TIMESTAMP NULL,
    INDEX cache_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

- [x] **Step 1: Write the failing tests:** `put/get` com array aninhado, int, bool e `null`; `get` de chave expirada devolve o default (gravar `expires_at` no passado direto no banco); `put` com objeto lança `InvalidArgumentException` e não grava; `add` em chave existente devolve `false`, em chave expirada devolve `true` e sobrescreve; `increment` em chave inexistente devolve `1`, depois `3` com `by: 2`; `remember` chama o callback uma vez só; `pull` apaga; `pruneExpired` apaga só as vencidas e devolve a quantidade; `CACHE_PREFIX` aplicado na chave gravada; no Postgres, `SELECT relpersistence FROM pg_class WHERE relname = 'cache'` devolve `u`.
- [x] **Step 2: Run nos dois bancos e ver falhar.**
- [x] **Step 3: Write migrations e `runMigrationFixture()`.**
- [x] **Step 4: Implement.** Encode com `json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)` depois de checar recursivamente que não há objeto. `add`/`increment` com SQL do driver tratando linha expirada como inexistente (`CASE WHEN expires_at IS NOT NULL AND expires_at <= agora THEN ...`). No MySQL, `add` usa `INSERT ... ON DUPLICATE KEY UPDATE` com a troca só quando expirado e confere `rowCount()` (1 inseriu, 2 trocou a expirada, 0 existia).
- [x] **Step 5: Run nos dois bancos, tudo verde. Testar a migration numa instalação existente** (`php scripts/migrate.php` com 001 a 005 já registradas: só a 006 roda).
- [x] **Step 6: Commit** `feat(cache): adicionar cache em tabela UNLOGGED no Postgres e InnoDB no MySQL`.

### Task 3: `App\Queue` (migrations 007 e 008)

**Files:**
- Create: `database/migrations/007_create_jobs_table.{mysql,pgsql}.sql`, `008_create_failed_jobs_table.{mysql,pgsql}.sql`, `app/Queue/Job.php`, `app/Queue/Queue.php`, `app/Queue/QueueManager.php`, `app/Queue/ReservedJob.php`, `app/Queue/QueueDriver.php`, `app/Queue/PostgresQueueDriver.php`, `app/Queue/MySqlQueueDriver.php`, `app/Queue/FailedJobRepository.php`, `app/Queue/InvalidJobPayload.php`, `scripts/tests/contracts/queue_driver_contract.php`
- Modify: `app/Database/Database.php` (`afterCommit(callable $fn): void`: roda na hora sem transação; com transação, depois do commit da mais externa; descartado no rollback)
- Modify: `.env.example` (`QUEUE_RETRY_AFTER=90`)
- Test: `scripts/tests/queue_test.php`, `scripts/tests/fixtures/TestJob.php` (job de teste que registra execuções num array estático e pode ser configurado para lançar)

**Interfaces:**
- `abstract class Job`: `public int $tries = 1; public array $backoff = [0]; public int $timeout = 60;`, `__construct(array $data = [])`, `abstract handle(): void`, `failed(\Throwable $e): void` (vazio), `data(): array`, `backoffFor(int $attempt): int`
- `Queue::push(Job $job, string $queue = 'default', int $delay = 0): string` (devolve o uuid), `Queue::reserve(array $queues): ?ReservedJob`, `Queue::delete(ReservedJob $job): void`, `Queue::release(ReservedJob $job, int $delay): void`, `Queue::fail(ReservedJob $job, \Throwable $e): void`, `Queue::size(string $queue = 'default'): int`, `Queue::failed(): array`, `Queue::retry(string $uuidOrAll): int`, `Queue::forgetFailed(string $uuid): bool`, `Queue::pruneFailed(int $days): int`, `Queue::swap(QueueDriver $d)`, `Queue::reset()`
- `Queue::push()` monta o JSON e chama `Database::shared()->afterCommit(fn () => $driver->push(...))`
- `QueueDriver` e `ReservedJob` exatamente como na spec de drivers (`push`, `reserve(array $queues, int $retryAfterSeconds)`, `delete`, `release`, `size`; `ReservedJob` com `id`, `queue`, `payload` em JSON, `attempts`, `reservation`). `Job::fromReserved(ReservedJob): Job` lança `InvalidJobPayload` se a classe não existe ou não estende `Job`
- `FailedJobRepository` (sempre no banco): `store`, `all`, `find`, `forget`, `prune`; `Queue::fail()` grava ali e chama `delete()` no driver

DDL Postgres (resumo):
```sql
CREATE TABLE jobs (
    id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    queue VARCHAR(64) NOT NULL,
    payload TEXT NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    reserved_at TIMESTAMP(0) NULL,
    available_at TIMESTAMP(0) NOT NULL,
    created_at TIMESTAMP(0) NOT NULL
);
CREATE INDEX jobs_available_index ON jobs (queue, available_at, id) WHERE reserved_at IS NULL;
CREATE INDEX jobs_reserved_index ON jobs (queue, reserved_at) WHERE reserved_at IS NOT NULL;

CREATE FUNCTION jobs_notify() RETURNS trigger AS $$
BEGIN
    PERFORM pg_notify('jobs', NEW.queue);
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER jobs_notify_after_insert AFTER INSERT ON jobs
    FOR EACH ROW EXECUTE FUNCTION jobs_notify();
```
MySQL: mesmas colunas (`BIGINT UNSIGNED AUTO_INCREMENT`), `INDEX jobs_queue_reserved_available_index (queue, reserved_at, available_at)`, sem trigger. `failed_jobs` igual nos dois, com `uuid CHAR(36) UNIQUE`.

Claim Postgres:
```sql
UPDATE jobs SET reserved_at = :now, attempts = attempts + 1
WHERE id = (
    SELECT id FROM jobs
    WHERE queue = :queue
      AND ((reserved_at IS NULL AND available_at <= :now2) OR reserved_at <= :expired)
    ORDER BY id
    LIMIT 1
    FOR UPDATE SKIP LOCKED
)
RETURNING id, queue, payload, attempts
```
O driver tenta as filas na ordem recebida (prioridade).

- [x] **Step 0: `Database::afterCommit()`** com testes próprios (sem transação roda na hora; aninhada roda só no commit externo; rollback descarta) e commit separado `feat(database): adicionar afterCommit`.
- [x] **Step 1: Write the failing tests:** `push` grava payload JSON com `job`, `data` e `uuid`; `delay` define `available_at` no futuro e o job não é reservado antes; `reserve` respeita a ordem das filas; **concorrência:** conexão A abre transação e reserva com o SQL do driver sem commitar, conexão B reserva e recebe outro job (ou `null`), depois A faz rollback; reserva vencida (`reserved_at` 200 s atrás com `QUEUE_RETRY_AFTER=90`) volta a ser reservável e `attempts` vira 2; `release` com delay; `fail` grava `failed_jobs` e apaga de `jobs` numa transação; `retry('all')` devolve os falhos para `jobs` com `attempts = 0`; `pruneFailed` por idade; `instantiate()` com classe fora de `Job` lança `InvalidJobPayload`; **Postgres:** `push` dentro de `Database::transaction()` com rollback não deixa job e uma conexão com `LISTEN jobs` não recebe notificação (`pgsqlGetNotify(..., 200)` devolve `false`); com commit, recebe `['message' => 'jobs', 'payload' => 'default', ...]`.
- [x] **Step 2: Run nos dois bancos e ver falhar.**
- [x] **Step 3: Write migrations.**
- [x] **Step 4: Implement.** `Queue::fail` usa `Database::transaction()`. Payload com `JSON_THROW_ON_ERROR`; `Job::data()` também precisa ser JSON puro (mesma checagem de objeto do `Cache`, extraída para `App\Helpers\Json::assertPlain()` ou método privado compartilhado, o que ficar mais simples).
- [x] **Step 5: Run nos dois bancos, tudo verde.**
- [x] **Step 6: Commit** `feat(queue): adicionar fila de jobs no banco com SKIP LOCKED e NOTIFY`.

### Task 4: Worker e scripts da fila

**Files:**
- Create: `app/Queue/Worker.php`, `app/Queue/WorkerOptions.php`, `app/Queue/QueueWaiter.php`, `app/Queue/PostgresListenWaiter.php`, `app/Queue/PollingWaiter.php`, `scripts/queue-work.php`, `scripts/queue-restart.php`, `scripts/queue-failed.php`, `scripts/queue-retry.php`, `scripts/queue-forget.php`
- Modify: `docker/php/Dockerfile` (`pcntl` no `docker-php-ext-install`), `docker-compose.yml` (serviço `worker`), `app/Core/Logger.php` (só se precisar de `setRequestId()` público para cada job)
- Test: `scripts/tests/queue_worker_test.php`

**Interfaces:**
- `WorkerOptions::fromArgv(array $argv): self` (`queues`, `sleep`, `maxJobs`, `maxTime`, `memory`), com erro claro para opção desconhecida
- `Worker::__construct(WorkerOptions $options, ?QueueWaiter $waiter = null, ?callable $clock = null)`
- `Worker::runNextJob(): ?string` (`processed`, `released`, `failed`, `null`)
- `Worker::run(): int` (loop; código de saída), `Worker::stop(): void`, `Worker::shouldStop(): ?string` (motivo: `signal`, `max_jobs`, `max_time`, `memory`, `restart`)
- `QueueWaiter::wait(array $queues, int $milliseconds): void` (contrato da spec de drivers). `PostgresListenWaiter`: `pgsqlGetNotify` na conexão dedicada. `PollingWaiter`: `usleep` com backoff e `reset()` quando processa um job. O `QueueManager` escolhe o waiter junto com o driver.

- [ ] **Step 1: Write the failing tests:** job com sucesso some de `jobs` e `runNextJob()` devolve `processed`; job que lança com `tries = 3` devolve `released` com `available_at` = agora + `backoff[0]`; na terceira falha devolve `failed`, chama `failed()` e grava `failed_jobs`; payload adulterado (`App\Core\Auth`) vai para `failed_jobs` sem instanciar; fila vazia devolve `null`; `shouldStop()` com `maxJobs = 2` depois de dois jobs devolve `max_jobs`; `stop()` faz o próximo `shouldStop()` devolver `signal`; chave `queue:restart` mais nova que o início do worker devolve `restart`; `WorkerOptions::fromArgv` com `--memory=abc` lança `InvalidArgumentException`.
- [ ] **Step 2: Run nos dois bancos e ver falhar.**
- [ ] **Step 3: Implement `Worker`, `WorkerOptions` e os `Waiter`.** Ordem do loop: `shouldStop()` → `runNextJob()` → se `null`, `waiter->wait(sleep)`. Antes de rodar o job: `pcntl_alarm($job->timeout)` com handler que loga `queue.timeout` (classe, uuid) e chama `exit(1)`; depois do job: `pcntl_alarm(0)`. Log por job com `request_id` novo, classe e uuid, sem o payload.
- [ ] **Step 4: Write scripts.** `queue-work.php`: `pcntl_async_signals(true)`, handlers de `SIGTERM`/`SIGINT`/`SIGQUIT` chamando `$worker->stop()`, `exit($worker->run())`. `queue-restart.php`: `Cache::put('queue:restart', time())`. Os outros chamam `Queue::failed/retry/forgetFailed` e imprimem uma linha por item.
- [ ] **Step 5: Dockerfile e compose.** Serviço `worker` com a mesma imagem, `command: php scripts/queue-work.php --queue=default`, `user: www-data`, `restart: unless-stopped`, `depends_on: [db]`.
- [ ] **Step 6: Teste manual** (registrar no PR): subir `worker`, enfileirar um job de teste por `docker compose exec app php -r ...`, ver o log; `docker compose stop worker` durante um job lento termina o job antes de sair; repetir no Postgres e ver que o job é pego sem esperar o `--sleep`.
- [ ] **Step 7: Run nos dois bancos, tudo verde.**
- [ ] **Step 8: Commit** `feat(queue): adicionar worker com sinais, timeout e reinicio`.

### Task 5: Agendador

**Files:**
- Create: `app/Scheduling/Schedule.php`, `app/Scheduling/ScheduledTask.php`, `app/Scheduling/CronExpression.php`, `app/Scheduling/ScheduleRunner.php`, `schedule.php`, `scripts/schedule-run.php`, `scripts/schedule-work.php`, `scripts/schedule-list.php`
- Modify: `docker-compose.yml` (serviço `scheduler`), `.htaccess` da raiz (negar `schedule.php`, como `routes.php`)
- Test: `scripts/tests/cron_expression_test.php`, `scripts/tests/schedule_test.php`

**Interfaces:**
- `CronExpression::__construct(string $expression)` (lança `InvalidArgumentException` com o campo inválido), `isDue(DateTimeImmutable $at): bool`, `nextRunAfter(DateTimeImmutable $at): DateTimeImmutable`
- `Schedule::call(string $name, callable $fn): ScheduledTask`, `Schedule::job(Job $job, string $queue = 'default'): ScheduledTask`, `Schedule::tasks(): array`
- `ScheduledTask`: `everyMinute()`, `everyFiveMinutes()`, `everyFifteenMinutes()`, `hourly()`, `hourlyAt(int $minute)`, `daily()`, `dailyAt(string $time)`, `weekly()`, `monthly()`, `cron(string $expr)`, `allowOverlapping()`, `name(): string`, `expression(): string`
- `ScheduleRunner::runDue(Schedule $schedule, DateTimeImmutable $at): array<string, string>` (nome → `ran`, `skipped_overlap`, `failed`)

- [ ] **Step 1: Write the failing tests:** `CronExpression` com `*`, `*/15`, `1-5`, `1,15,30`, `0 7 * * 1` (segunda às 7h), dia do mês e dia da semana juntos (regra do cron: basta um dos dois quando ambos são restritos), expressão com 6 campos lança erro; `nextRunAfter` cruzando virada de mês; `dailyAt('03:10')` vira `10 3 * * *`; `runDue` roda só as tarefas devidas; tarefa que lança não impede as seguintes e devolve `failed`; tarefa com o lock já ocupado por outra conexão devolve `skipped_overlap`; `Schedule::job` enfileira em vez de executar; duas tarefas com o mesmo nome lançam erro ao registrar.
- [ ] **Step 2: Run e ver falhar.**
- [ ] **Step 3: Implement.** `runDue` usa `Lock::attempt('schedule:' . $name, ...)` salvo `allowOverlapping()`. Erros vão para `Logger::error` com o nome da tarefa.
- [ ] **Step 4: Write `schedule.php`** com as tarefas do core: `cache:prune` (hourly), `queue:prune-failed` (dailyAt 03:10, 30 dias), `uploads:stale` (everyFifteenMinutes). Scripts: `schedule-run.php` (um minuto, horário truncado no minuto), `schedule-work.php` (loop alinhado ao início de cada minuto, com sinais como o worker), `schedule-list.php` (nome, expressão, próxima execução).
- [ ] **Step 5: Compose:** serviço `scheduler` com `command: php scripts/schedule-work.php`.
- [ ] **Step 6: Run nos dois bancos, tudo verde.**
- [ ] **Step 7: Commit** `feat(scheduling): adicionar agendador com cron e trava contra sobreposicao`.

### Task 6: `Mailer::queue()`

**Files:**
- Create: `app/Mail/SendMailJob.php`
- Modify: `app/Mail/Message.php` (`toArray(): array` e `static fromArray(array): self`, anexos em base64), `app/Mail/Mailer.php` (`queue()`), `app/Mail/ArrayTransport.php` se o fake precisar registrar os enfileirados
- Test: `scripts/tests/mail_queue_test.php`

**Interfaces:**
- `Mailer::queue(Mailable $mail, string $queue = 'emails'): bool` (`false` + warning no log se o `build()` falhar, como o `send()`)
- `SendMailJob extends Job` com `$tries = 3`, `$backoff = [30, 120, 600]`; `handle()` lança se o transporte devolver `false`, para a fila tentar de novo
- `Message::toArray()`/`fromArray()` com ida e volta exata (assunto, remetente, destinatários, html, texto, anexos)

- [ ] **Step 1: Write the failing tests:** ida e volta de `Message` com anexo binário; `Mailer::queue()` grava um job na fila `emails` com a mensagem pronta; rodar `Worker::runNextJob()` com `Mailer::fake()` entrega a mesma mensagem; transporte que falha faz o job voltar (`released`); `Mailer::queue()` de um `Mailable` com endereço inválido devolve `false` e não enfileira.
- [ ] **Step 2: Run e ver falhar. Step 3: Implement. Step 4: Run nos dois bancos.**
- [ ] **Step 5: Commit** `feat(mail): adicionar envio de e-mail pela fila`.

### Task 7: `App\Search` (migration 009)

**Files:**
- Create: `database/migrations/009_add_search_support.pgsql.sql`, `009_add_search_support.mysql.sql` (vazio, registrado como `empty` pelo Migrator), `app/Search/Search.php`, `app/Search/SearchDriver.php`, `app/Search/PostgresSearchDriver.php`, `app/Search/MySqlSearchDriver.php`, `docs/busca.md`
- Test: `scripts/tests/search_test.php` (tabela `articles` de teste criada com o DDL de cada driver, igual ao do `docs/busca.md`)

009 Postgres:
```sql
CREATE EXTENSION IF NOT EXISTS unaccent;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

CREATE FUNCTION f_unaccent(text) RETURNS text
    LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT
    AS $$ SELECT public.unaccent('public.unaccent', $1) $$;
```

Exemplo de tabela com busca (vai para o `docs/busca.md` e para o teste):
```sql
-- Postgres
search_vector tsvector GENERATED ALWAYS AS (
    setweight(to_tsvector('portuguese', f_unaccent(coalesce(title, ''))), 'A') ||
    setweight(to_tsvector('portuguese', f_unaccent(coalesce(body, ''))), 'B')
) STORED
CREATE INDEX articles_search_index ON articles USING GIN (search_vector);

-- MySQL
FULLTEXT INDEX articles_search_index (title, body)
```

**Interfaces:**
- `Search::for(string $table, string $term, ?Database $db = null): ?array` com `where`, `order` e `params`. Postgres usa a coluna `search_vector`; MySQL lê as colunas do índice `FULLTEXT` de nome `<tabela>_search_index` em `information_schema.STATISTICS` (cacheado por processo).
- `Search::terms(string $term): array` (palavras limpas, minúsculas, sem operador, no máximo 10)
- Postgres: `where = 'search_vector @@ to_tsquery(\'portuguese\', f_unaccent(:search_query))'`, `order = 'ts_rank(search_vector, to_tsquery(...)) DESC'`, `params['search_query'] = 'palavra1:* & palavra2:*'` (dois placeholders no SQL, um por ocorrência)
- MySQL: `where = 'MATCH(title, body) AGAINST(:search_query IN BOOLEAN MODE)'`, `order` com o mesmo `MATCH` e `:search_query2`, `params = '+palavra1* +palavra2*'`

- [ ] **Step 1: Write the failing tests:** "Ação" encontra "acao" e "AÇÃO" nos dois bancos; prefixo ("relat" encontra "relatório"); duas palavras exigem as duas (AND); título pesa mais que corpo na ordem; os termos do Review Focus 5 não lançam erro e símbolos puros devolvem `null`; `terms()` limita a 10 palavras; tabela sem índice de busca no MySQL lança erro claro com o nome esperado do índice.
- [ ] **Step 2: Run nos dois bancos e ver falhar.**
- [ ] **Step 3: Write migration 009 e `docs/busca.md`** (DDL dos dois bancos, uso num repositório com `paginate`, gotcha do `innodb_ft_min_token_size`).
- [ ] **Step 4: Implement. Step 5: Run nos dois bancos.**
- [ ] **Step 6: Commit** `feat(search): adicionar busca textual com tsvector e FULLTEXT`.

### Task 8: `scripts/doctor.php`, docs e mudança de premissa no CLAUDE.md

**Files:**
- Create: `scripts/doctor.php`, `docs/filas-e-agendamento.md`
- Modify: `CLAUDE.md`, `README.md` (seção de deploy), `app/Core/Requirements.php` (itens informativos, não fatais, de `pcntl` e `posix` com o texto "necessário para o worker (CLI)")
- Test: `scripts/tests/doctor_test.php` (as checagens são funções puras que recebem os fatos; o script só coleta e imprime)

- [ ] **Step 1: Write the failing tests** para as checagens: versão MySQL `5.7.44` reprova (`SKIP LOCKED`), `8.0.36` passa, MariaDB `10.5.x` reprova e `10.6.x` passa; Postgres sem `unaccent` reprova com a instrução `CREATE EXTENSION`; tabela `jobs` ausente reprova pedindo `php scripts/migrate.php`.
- [ ] **Step 2: Implement `doctor.php`** (saída `[ok]`/`[falha]` por linha, código de saída 1 se algo fatal falhar).
- [ ] **Step 3: Write `docs/filas-e-agendamento.md`:** crontab, `supervisord.conf` (`numprocs`, `stopsignal=TERM`, `stopwaitsecs` maior que o maior `timeout`), unit do systemd, roteiro de deploy (código → `migrate.php` → `queue-restart.php`), como escrever um job, gotchas da spec.
- [ ] **Step 4: Update CLAUDE.md:**
  - "What this project is": trocar a restrição de hospedagem compartilhada só com FTP pela premissa nova (servidor com CLI, cron e supervisor), mantendo "zero runtime dependencies, no Composer, no Node build";
  - "Commands": worker, agendador, `doctor.php`, `queue-restart.php`;
  - nova seção "Queue, cache, locks, schedule, search" com as APIs, o link para `docs/filas-e-agendamento.md` e `docs/busca.md` e os gotchas;
  - "Tests": regra de rodar nos dois bancos quem mexer em `App\Lock`, `App\Cache`, `App\Queue`, `App\Scheduling` ou `App\Search`.
- [ ] **Step 5: Run nos dois bancos. Step 6: Commit** `docs: atualizar premissa de deploy e documentar filas, cache e agendamento`.

### Task 9: Rodada final e PR

- [ ] **Step 1:** instalação limpa pelo `/install` em MySQL e em Postgres (volumes zerados), com `worker` e `scheduler` de pé; `php scripts/doctor.php` verde nos dois.
- [ ] **Step 2:** instalação MySQL existente (001 a 005 registradas) atualizada com `php scripts/migrate.php`: rodam só 006 a 009, e a 009 entra como `empty`.
- [ ] **Step 3:** suíte completa nos dois bancos, resultado colado no PR.
- [ ] **Step 4:** roteiro manual do Review Focus 1, 2 e 6 com dois workers (`docker compose up -d --scale worker=2`) e um job lento, registrado no PR.
- [ ] **Step 5:** abrir o PR com a lista de "Decisões do Claude" da spec para o dono confirmar.
