# Filas, cache, locks, agendamento e busca no banco (design)

Data: 2026-12-02. Branch sugerida: `feature/filas-cache-agendamento`. Fora do roteiro das 7 fases, depois de `suporte-postgres`.

## Intenção

Dar ao boilerplate os recursos de infraestrutura que hoje cada projeto teria que montar na mão (fila de jobs com workers, cache, locks distribuídos, tarefas agendadas e busca textual), **usando só o banco que o projeto já tem**, sem Redis, RabbitMQ ou Elasticsearch.

O banco é escolhido no instalador (`DB_CONNECTION=mysql|pgsql`). Cada recurso tem uma implementação por driver que usa o melhor que aquele banco oferece:

| Recurso | PostgreSQL | MySQL |
|---|---|---|
| Cache | tabela `UNLOGGED` (sem WAL) | tabela InnoDB |
| Fila: claim | `UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING *` | transação curta: `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE` |
| Fila: acordar worker | `LISTEN`/`NOTIFY` (trigger com `pg_notify`) | polling com backoff adaptativo |
| Lock | `pg_try_advisory_lock` | `GET_LOCK(nome, 0)` |
| Busca | `tsvector` gerado + GIN, config `portuguese`, `unaccent` | `FULLTEXT` em `BOOLEAN MODE`, collation `utf8mb4_0900_ai_ci` |

**Contratos e padrão:** cache, fila e locks seguem os contratos de `2026-12-02-drivers-e-redis-design.md` (Facade + Manager + Adapter), para o Redis poder entrar depois só por `.env`. Onde esta spec e aquela divergirem, vale a de drivers.

Referência de técnica: *How to use PostgreSQL as a cache, queue and search engine* (freeCodeCamp). Referência de comportamento da fila: o driver `database` do Laravel (`reserved_at` + `retry_after`, `failed_jobs`, backoff por tentativa).

## Mudança de premissa (dono, 2026-12-02)

**O alvo de produção deixa de ser hospedagem compartilhada só com FTP.** A partir daqui o boilerplate assume um servidor com:
- PHP CLI disponível, com `pcntl` e `posix`;
- cron do sistema (uma linha por projeto);
- um supervisor de processos para os workers (Supervisor ou systemd);
- acesso para rodar `scripts/migrate.php` e reiniciar os workers no deploy;
- PostgreSQL 13+ com permissão de `CREATE EXTENSION` (`unaccent`, `pg_trgm`), ou MySQL 8.0.1+ / MariaDB 10.6+ (por causa do `SKIP LOCKED`).

Consequências:
- O CLAUDE.md ("What this project is", "Architecture", "Commands") é atualizado: some a frase "shared, FTP-only hosting with no SSH, no Composer, no Node" como restrição de deploy. **Continua valendo:** zero dependência de runtime, sem Composer, sem build de Node em produção.
- O `/admin/atualizar` continua existindo (é útil e já testado), mas o caminho oficial de deploy passa a ser: subir o código, `php scripts/migrate.php`, `php scripts/queue-restart.php`.
- As limpezas oportunistas por sorteio que já existem (`RateLimiter::cleanupExpired`, retenção do `Logger`) **ficam como estão**. O agendador ganha tarefas equivalentes, mas não remove as atuais nesta entrega.

## Decisões já tomadas (dono, 2026-12-02)

- Cada recurso usa os recursos nativos do banco escolhido na instalação. Trocar de banco depois de instalado **não é suportado**.
- Workers de longa duração com cron e supervisor estão garantidos no servidor.
- A fila segue o modelo do Laravel: a transação do claim é curta e **não fica aberta durante a execução do job**. Worker que morre devolve o job pela expiração da reserva (`retry_after`).
- LISTEN/NOTIFY é usado no Postgres para acordar os workers; o MySQL usa polling.
- Sem Redis nesta entrega.

## Objetivos

### 1. Locks (`App\Lock`)

Base para o agendador (sem sobreposição) e disponível para os projetos.

```php
Lock::attempt('relatorio-mensal', function () { ... });   // true se rodou, false se outro processo tem o lock
$lock = Lock::acquire('importacao'); ... $lock->release(); // null se ocupado
```

- Postgres: `pg_try_advisory_lock(hashtextextended(:name, 0))` / `pg_advisory_unlock`. MySQL: `GET_LOCK(:name, 0)` / `RELEASE_LOCK` (nome limitado a 64 caracteres; nomes maiores viram `sha1`).
- O lock é **de sessão**: vale enquanto a conexão do processo estiver viva. Processo que morre libera o lock sozinho.
- `attempt()` libera no `finally`, mesmo se o callback lançar.
- O contrato `LockProvider` tem TTL e token de dono (ver spec de drivers). No banco o TTL é ignorado, porque o lock de sessão já some quando o processo morre.

### 2. Cache (`App\Cache`)

API estática no estilo do `RateLimiter`/`Mailer`:

```php
Cache::get('chave', $default);
Cache::put('chave', $valor, 600);            // TTL em segundos; null = sem expiração
Cache::add('chave', $valor, 60);             // só grava se não existir (ou se expirou); bool
Cache::remember('chave', 600, fn () => ...);
Cache::increment('chave', 1);                // atômico; cria com o valor se não existir
Cache::forget('chave');
Cache::pull('chave');
Cache::pruneExpired(): int;                  // usado pelo agendador
```

- Tabela `cache (cache_key VARCHAR(191) PK, value TEXT NOT NULL, expires_at TIMESTAMP(0) NULL)`, com índice em `expires_at`. No Postgres a tabela é `UNLOGGED`.
- **Valores em JSON, nunca `serialize()`/`unserialize()`**: só escalares e arrays. Objeto lança `InvalidArgumentException` no `put`. Isso fecha a porta de injeção de objeto PHP por quem conseguir escrever na tabela.
- Leitura sempre filtra `expires_at IS NULL OR expires_at > utcNow()`. Escrita usa `dialect()->upsert()`. `add()` e `increment()` têm SQL próprio por driver (mesma ideia do `hitSql()` do `RateLimiter`), para tratar a linha expirada como inexistente.
- Prefixo opcional (`config('cache.prefix')`, vindo de `CACHE_PREFIX`), para duas aplicações num mesmo banco.

### 3. Fila (`App\Queue`)

```php
final class GenerateReportJob extends Job
{
    public int $tries = 3;
    public array $backoff = [10, 60, 300];   // segundos por tentativa; o último se repete
    public int $timeout = 120;               // segundos; precisa ser menor que QUEUE_RETRY_AFTER

    public function __construct(private readonly array $data) {}
    public function handle(): void { ... }
    public function failed(\Throwable $error): void { ... }   // opcional
}

Queue::push(new GenerateReportJob(['report_uuid' => $uuid]));
Queue::push($job, queue: 'emails', delay: 30);
```

- **Payload em JSON:** `{"job": "App\\Jobs\\GenerateReportJob", "data": {...}, "uuid": "..."}`. O job é reconstruído com `new $class($data)`. O worker só instancia classes que estendem `App\Queue\Job` (checagem antes do `new`). Nada de `unserialize()`.
- Tabela `jobs`: `id`, `queue VARCHAR(64)`, `payload TEXT`, `attempts INT`, `reserved_at TIMESTAMP(0) NULL`, `available_at TIMESTAMP(0)`, `created_at TIMESTAMP(0)`. Índice para o claim: Postgres parcial `(queue, available_at) WHERE reserved_at IS NULL`; MySQL composto `(queue, reserved_at, available_at)`.
- Tabela `failed_jobs`: `id`, `uuid` único, `queue`, `payload`, `exception TEXT`, `failed_at`.
- **Claim:** pega o job mais antigo da fila que está livre (`reserved_at IS NULL AND available_at <= agora`) **ou** com a reserva vencida (`reserved_at <= agora - QUEUE_RETRY_AFTER`), marca `reserved_at = agora`, `attempts = attempts + 1` e faz commit antes de rodar.
- **Sucesso:** apaga a linha. **Erro com tentativas sobrando:** volta para a fila com `reserved_at = NULL` e `available_at = agora + backoff`. **Erro na última tentativa:** numa transação, grava em `failed_jobs` e apaga de `jobs`; chama `failed()` e registra `Logger::error` com o `uuid` do job.
- **Postgres:** trigger `AFTER INSERT ON jobs` chama `pg_notify('jobs', NEW.queue)`. O NOTIFY só é entregue no commit, então um job enfileirado dentro de `Database::transaction()` só acorda o worker quando os dados que ele vai ler já existem.
- `Queue::push()` passa por `Database::afterCommit()`: dentro de uma transação, o job só é gravado depois do commit.
- `Queue::size($queue)`, `Queue::failed()`, `Queue::retry($uuid|'all')`, `Queue::forgetFailed($uuid)`, `Queue::pruneFailed($days)`.

### 4. Worker (`scripts/queue-work.php`)

```bash
php scripts/queue-work.php --queue=default,emails --sleep=3 --max-jobs=500 --max-time=3600 --memory=128
```

- Loop: `claim` → executa → repete. Fila vazia: no Postgres espera com `PDO::pgsqlGetNotify(PDO::FETCH_ASSOC, sleep * 1000)` numa **conexão dedicada** ao `LISTEN` (o `pgsqlGetNotify` serve ao mesmo tempo de espera e de polling de segurança); no MySQL dorme com backoff de 0,2 s até `--sleep`.
- **Encerramento gracioso:** `pcntl_async_signals(true)` e handlers para `SIGTERM`, `SIGINT` e `SIGQUIT`. O worker termina o job atual e sai com código 0.
- **Timeout do job:** `pcntl_alarm($job->timeout)`. Estourou: registra no log e mata o processo (código 1); o supervisor sobe outro e o job volta pela expiração da reserva.
- **Reinício limpo:** sai sozinho ao atingir `--max-jobs`, `--max-time` ou `--memory` (MB). `scripts/queue-restart.php` grava `queue:restart` no cache com o timestamp atual; cada worker confere essa chave entre jobs e sai se ela for mais nova que o seu início. É o que o deploy chama.
- Cada job roda com `request_id` próprio no `Logger`, para o log de um job ficar agrupado.
- Comandos auxiliares em `scripts/`: `queue-failed.php` (lista), `queue-retry.php <uuid|all>`, `queue-forget.php <uuid>`.

### 5. Agendador (`schedule.php` + `scripts/schedule-run.php`)

Uma única linha no cron do servidor:

```
* * * * * cd /caminho/do/projeto && php scripts/schedule-run.php >> /dev/null 2>&1
```

As tarefas ficam em `schedule.php` na raiz, no mesmo formato do `routes.php`:

```php
return function (Schedule $schedule): void {
    $schedule->call('cache:prune', fn () => Cache::pruneExpired())->hourly();
    $schedule->call('queue:prune-failed', fn () => Queue::pruneFailed(30))->dailyAt('03:10');
    $schedule->call('uploads:stale', fn () => (new UploadService())->removeStaleStaging(time() - 3600))->everyFifteenMinutes();
    $schedule->job(new GenerateReportJob([...]))->cron('0 7 * * 1');   // enfileira em vez de rodar no cron
};
```

- Frequências: `everyMinute`, `everyFiveMinutes`, `everyFifteenMinutes`, `hourly`, `hourlyAt(m)`, `daily`, `dailyAt('HH:MM')`, `weekly`, `monthly`, `cron('expr')`. Expressões de 5 campos com `*`, listas, intervalos e passos, avaliadas no fuso de `date.timezone` (o mesmo do `LocalTime`).
- **Sem sobreposição por padrão:** cada tarefa roda dentro de `Lock::attempt('schedule:' . $nome, ...)`. Isso também protege contra dois servidores com o mesmo cron.
- Falha de uma tarefa vai para o log e **não impede as outras** do mesmo minuto.
- `scripts/schedule-list.php` mostra as tarefas e a próxima execução de cada uma. `scripts/schedule-work.php` roda o agendador em loop a cada minuto (só para o dev no Docker).

### 6. E-mail pela fila

`Mailer::queue(Mailable $mail): bool` monta a mensagem **no request** (`$mail->build()`, que já valida endereços e renderiza o template) e enfileira um `SendMailJob` com a `Message` em JSON (anexos em base64). O worker só envia. Assim o worker não precisa reconstruir o `Mailable` nem renderizar views.

- `Mailer::send()` continua síncrono e com o mesmo contrato.
- `Mailer::fake()` também captura o `queue()`.
- O reset de senha **continua síncrono** nesta entrega (o usuário espera o e-mail na hora; mudar isso é decisão de produto).

### 7. Busca textual (`App\Search`)

Busca é por tabela, então o core entrega o **helper e o padrão**, e cada projeto declara as colunas na própria migration:

```php
$search = Search::for('posts', $term);   // null se o termo ficou vazio depois de limpo
// ['where' => '...', 'order' => '...', 'params' => [...]]
```

- **Postgres:** coluna `search_vector tsvector GENERATED ALWAYS AS (...) STORED` com pesos (`setweight` A/B), índice GIN, config `portuguese` e `f_unaccent()` (wrapper `IMMUTABLE` de `unaccent`, criado na migration do core, porque `unaccent` puro não pode ser usado em coluna gerada). Consulta com `to_tsquery` montado pelo helper: cada palavra vira `palavra:*` (prefixo) e as palavras são ligadas com `&`. Ordena por `ts_rank`.
- **MySQL:** índice `FULLTEXT` nas colunas; consulta `MATCH(...) AGAINST(:q IN BOOLEAN MODE)` com cada palavra como `+palavra*`. Ordena pelo score do próprio `MATCH`. A collation `utf8mb4_0900_ai_ci` já ignora acento.
- O helper **remove os operadores** de cada sintaxe do termo do usuário (`+ - < > ( ) ~ * " @` no MySQL; `& | ! ( ) : * <->` no Postgres). Termo do usuário nunca vira sintaxe de busca.
- `pg_trgm` entra na migration do core (extensão) para quem quiser similaridade (`%`, `similarity()`) em nomes curtos; o helper não depende dela.
- `docs/busca.md` traz o exemplo completo: migration `.mysql.sql`/`.pgsql.sql` de uma tabela com busca e o uso no repositório.

### 8. Ambiente de dev e deploy

- Dockerfile instala `pcntl` (o `posix` já vem na imagem oficial).
- docker-compose ganha `worker` (`php scripts/queue-work.php`) e `scheduler` (`php scripts/schedule-work.php`), com a mesma imagem do `app` e `restart: unless-stopped`.
- `docs/filas-e-agendamento.md`: linha do crontab, exemplo de `supervisord.conf` e de unit do systemd (`Restart=always`, `KillSignal=SIGTERM`, `TimeoutStopSec` maior que o maior `timeout` de job), roteiro de deploy e como escrever um job.
- `scripts/doctor.php`: checagem em CLI do que o instalador web não enxerga (`pcntl`, `posix`, versão do banco com `SKIP LOCKED`, extensões `unaccent`/`pg_trgm` no Postgres, tabelas criadas, permissão de escrita em `storage/` para o usuário do worker).

### 9. Testes

- Ficam no runner próprio (`scripts/test_install.php`), sem PHPUnit.
- **Exceção à regra da suíte:** os testes de `Lock`, `Cache`, `Queue`, `Search` e do worker **rodam nos dois bancos no PR** (MySQL e Postgres), porque cada um tem SQL diferente. A regra fica escrita no CLAUDE.md: mexeu nesses namespaces, roda nos dois.
- O worker é testável sem loop: `Worker::runNextJob(): ?string` (devolve `processed`, `released`, `failed` ou `null` com fila vazia) e o loop só chama esse método. Sinais são testados chamando o handler direto (`$worker->stop()`), não com `posix_kill`.
- Concorrência do claim: um teste abre duas conexões, reserva um job pela primeira dentro de uma transação aberta e confere que a segunda pega **outro** job (ou nenhum), não o mesmo.

## Configuração

Regra do projeto: **o `.env` só é lido dentro de `config/*.php`**; o código usa `config()`. Toda variável citada nesta spec entra assim:

| Arquivo | Chaves (variável do `.env`) |
|---|---|
| `config/cache.php` | `driver` (`CACHE_DRIVER`), `prefix` (`CACHE_PREFIX`), `stats` (`CACHE_STATS`, bool) |
| `config/queue.php` | `driver` (`QUEUE_DRIVER`), `retry_after` (`QUEUE_RETRY_AFTER`, int, 90), `heartbeat` (`QUEUE_HEARTBEAT`, int, 10), `monitored` (`QUEUE_MONITORED`, lista separada por vírgula) |
| `config/lock.php` | `driver` (`LOCK_DRIVER`) |
| `config/monitoring.php` | limites do `health-check.php` e retenções (spec de monitoramento) |

Opções de linha de comando dos workers (`--sleep`, `--memory`...) não passam pela config: são do processo.

Managers, Inspectors e Monitors são registrados em `app/bindings.php` (Managers como `singleton`) e criados pelo container; as fachadas pegam o Manager com `app()`.

## Não-objetivos

- Redis, Memcached, APCu ou outro backend de cache/fila.
- Pub/sub genérico de eventos (`EventBus`) e broadcasting para o navegador. O `NOTIFY` fica restrito a acordar workers.
- Painel no `/admin` para jobs falhos (só scripts CLI nesta entrega).
- Batches, chains, rate limit por job e prioridade numérica de fila (a ordem das filas em `--queue` já dá prioridade).
- Migrar `RateLimiter` para o `Cache`.
- Trocar o reset de senha para envio pela fila.
- Suporte a hospedagem sem CLI/cron.

## Anti-objetivos

- Job executado duas vezes **ao mesmo tempo** por dois workers.
- Job perdido porque o worker morreu no meio.
- `unserialize()` de qualquer coisa vinda do banco.
- Termo de busca do usuário interpretado como operador ou chegando ao SQL sem placeholder.
- Worker que segura uma transação aberta enquanto o job roda.
- Tarefa agendada rodando em dobro porque o minuto anterior ainda não terminou.
- Senha, token ou dados pessoais no payload logado (o `Logger` já redige as chaves sensíveis; o worker loga o `uuid` e a classe do job, nunca o payload inteiro).

## Gotchas para o CLAUDE.md

- `QUEUE_RETRY_AFTER` (padrão 90 s) precisa ser **maior** que o `timeout` de qualquer job, senão um job lento é entregue a outro worker enquanto ainda roda.
- Job precisa ser **idempotente**: com `retry_after`, um job pode rodar de novo se o worker morreu depois de executar e antes de apagar a linha.
- Job recebe dados simples (ids públicos, uuids), não linhas inteiras: o dado pode mudar entre o `push` e a execução.
- `LISTEN` precisa de conexão dedicada e **não funciona atrás do PgBouncer em modo transaction**.
- Tabela `UNLOGGED` é esvaziada depois de um crash do Postgres. Só cache vai para ela, nunca fila.
- `innodb_ft_min_token_size` (padrão 3) faz o MySQL ignorar palavras curtas; o Postgres não. Busca por "TI" se comporta diferente nos dois.
- Depois do deploy, sempre `php scripts/queue-restart.php`: worker antigo continua com o código antigo em memória.

## Decisões do Claude (confira ao ler)

- Payload em JSON com construtor `__construct(array $data)`, em vez de serializar o objeto do job. Mais restrito que o Laravel, mas sem `unserialize()`.
- Cache só aceita escalares e arrays, pelo mesmo motivo.
- Postgres exige `unaccent` e `pg_trgm` (a migration do core cria as extensões). Se o dono preferir manter o Postgres sem extensões, a busca cai para `to_tsvector('portuguese', ...)` sem `unaccent`, e a migration perde as duas linhas.
- `Mailer::queue()` enfileira a mensagem já montada, não o `Mailable`.
- Tempos no banco em `TIMESTAMP(0)` UTC (padrão do projeto), não em inteiro Unix como no Laravel.
- Conexão dedicada só para o `LISTEN`; os jobs usam a conexão normal (`Database::shared()`).
- Os scripts CLI seguem o padrão do `scripts/migrate.php` (um arquivo por comando), sem criar um "artisan" agora.
- Fachadas delegam a um Manager por recurso (`CacheManager`, `QueueManager`, `LockManager`), que escolhe o Adapter por `CACHE_DRIVER`/`QUEUE_DRIVER`/`LOCK_DRIVER` (só `database` por enquanto).
- Namespaces por área, como `App\Mail` e `App\Storage`: `App\Lock`, `App\Cache`, `App\Queue`, `App\Scheduling`, `App\Search`.
