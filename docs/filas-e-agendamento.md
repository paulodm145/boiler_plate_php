# Filas, cache, locks e agendamento

Por padrão, tudo roda no banco que o projeto já tem (PostgreSQL ou MySQL/MariaDB), escolhido na instalação; cache, fila e locks também podem ir para o Redis. Cada recurso usa o que aquele banco oferece de melhor:

| Recurso | PostgreSQL | MySQL / MariaDB |
|---|---|---|
| Cache | tabela `UNLOGGED` (sem WAL) | tabela InnoDB |
| Fila | `UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING` | `SELECT ... FOR UPDATE SKIP LOCKED` + `UPDATE` numa transação curta |
| Acordar o worker | `LISTEN`/`NOTIFY` (trigger na tabela `jobs`) | polling com backoff (200 ms até `--sleep`) |
| Lock | `pg_try_advisory_lock` | `GET_LOCK` |

Requisitos: PHP CLI com `pcntl` e `posix`, cron, um supervisor de processos (Supervisor ou systemd), MySQL 8.0.1+ / MariaDB 10.6+ ou PostgreSQL 13+. Confira tudo com:

```bash
sudo -u www-data php scripts/doctor.php
```

Configuração (só em `config/*.php`; o código lê `config()`):

| `.env` | Config | Padrão |
|---|---|---|
| `CACHE_DRIVER` | `cache.driver` | `database` |
| `CACHE_PREFIX` | `cache.prefix` | vazio |
| `QUEUE_DRIVER` | `queue.driver` | `database` |
| `QUEUE_RETRY_AFTER` | `queue.retry_after` | `90` |
| `LOCK_DRIVER` | `lock.driver` | `database` |

Cada área pode ir para o Redis sozinha (`CACHE_DRIVER=redis`, por exemplo, com a fila ainda no banco). Veja a seção **Redis** abaixo.

## Fila

### Escrevendo um job

```php
namespace App\Jobs;

use App\Queue\Job;

final class GenerateReportJob extends Job
{
    public int $tries = 3;                 // tentativas no total
    public array $backoff = [10, 60, 300]; // espera antes da 2ª, 3ª... (o último se repete)
    public int $timeout = 120;             // segundos; menor que queue.retry_after

    public function handle(): void
    {
        $uuid = $this->data()['report_uuid'];
        // ...
    }

    public function failed(\Throwable $error): void
    {
        // opcional: avisar alguém, marcar o relatório como falho
    }
}
```

```php
use App\Queue\Queue;

Queue::push(new GenerateReportJob(['report_uuid' => $uuid]));          // fila default
Queue::push(new GenerateReportJob([...]), 'reports', delay: 60);       // outra fila, daqui a 60 s
```

- **Dados simples:** o job recebe um `array` de escalares e arrays, gravado em JSON e devolvido no construtor (`new GenerateReportJob($data)`). Objeto lança `InvalidArgumentException` no `push`. Nada de `serialize()`.
- **Identificadores, não linhas:** passe o uuid e leia o registro no `handle()`. O dado pode mudar entre o `push` e a execução.
- **Idempotente:** se o worker morrer depois de executar e antes de apagar o job, ele roda de novo quando a reserva vence. Escreva o `handle()` para aguentar isso.
- **Depois do commit:** `Queue::push()` dentro de `Database::transaction()` só grava o job no commit (`Database::afterCommit()`); no rollback, o job some. Assim o worker nunca procura uma linha que ainda não existe.

### O que acontece com cada job

1. O worker reserva o job (`reserved_at`, `attempts + 1`) e faz commit na hora. Nenhuma transação fica aberta enquanto o job roda.
2. Sucesso: o job é apagado.
3. Exceção com tentativas sobrando: volta para a fila com o `backoff` da tentativa.
4. Exceção na última tentativa: vai para `failed_jobs` com a classe, a mensagem e a pilha **sem os argumentos das chamadas**, e o `failed()` do job é chamado.
5. Timeout (`$timeout`): o worker registra `queue.timeout` no log e morre; o supervisor sobe outro, e o job volta quando a reserva vence (`queue.retry_after`).
6. Job reservado mais vezes que `$tries` (o worker morreu em todas): vai direto para `failed_jobs`, sem rodar de novo.
7. Payload inválido (classe que não existe ou não estende `Job`): vai para `failed_jobs` sem instanciar nada.

### Worker

```bash
php scripts/queue-work.php --queue=high,default --sleep=3 --max-jobs=500 --max-time=3600 --memory=128
```

| Opção | Efeito |
|---|---|
| `--queue` | filas atendidas, na ordem de prioridade (padrão `default`) |
| `--sleep` | espera máxima, em segundos, com a fila vazia (padrão 3) |
| `--max-jobs` | sai depois de N jobs (0 = sem limite) |
| `--max-time` | sai depois de N segundos (0 = sem limite) |
| `--memory` | sai ao passar de N MB (padrão 128) |

O worker sai sozinho em `--max-jobs`, `--max-time`, `--memory` e depois de `scripts/queue-restart.php`, sempre entre um job e outro, e o supervisor sobe um processo novo. `SIGTERM`, `SIGINT` e `SIGQUIT` fazem ele terminar o job atual e sair com 0. Um sinal interrompe chamadas bloqueantes do job (um `sleep()`, por exemplo, termina antes do tempo).

Comandos da fila:

```bash
php scripts/queue-failed.php            # lista os falhos: uuid, fila, quando, classe, erro
php scripts/queue-retry.php <uuid|all>  # devolve para a fila com tentativas zeradas
php scripts/queue-forget.php <uuid>     # apaga um falho
php scripts/queue-restart.php           # workers saem depois do job atual (rodar no deploy)
```

### E-mail pela fila

```php
Mailer::queue((new InvoiceMail($invoice))->to($client['email']));   // fila emails
```

O e-mail é montado no request (template, endereços, anexos, que viram base64) e o worker só envia, com 3 tentativas e backoff de 30, 120 e 600 s. `Mailer::send()` continua síncrono. Rode um worker com `--queue=emails` (ou inclua `emails` na lista). O reset de senha continua síncrono.

## Cache

```php
use App\Cache\Cache;

Cache::remember('dashboard:totals', 600, fn () => $repository->totals());
Cache::put('key', ['a' => 1], 60);   // TTL em segundos; null = sem expiração; 0 ou negativo apaga
Cache::get('key', $default);
Cache::add('key', $value, 60);       // só grava se não existir (ou se venceu); bool
Cache::increment('hits:' . $day);    // atômico
Cache::forget('key');
Cache::pull('key');
```

Valores em JSON: só escalares e arrays. A tabela do Postgres é `UNLOGGED`: mais rápida, mas esvaziada depois de um crash do banco, o que é aceitável para cache e nunca usado para a fila. Itens vencidos somem da leitura na hora e da tabela pela tarefa agendada `cache:prune`.

## Locks

```php
use App\Lock\Lock;

Lock::attempt('import:' . $uuid, function () { ... });   // true se rodou, false se outro processo tem o lock

$lock = Lock::acquire('rebuild-index');                   // null se ocupado
try { ... } finally { $lock?->release(); }
```

O lock é da conexão com o banco: se o processo morrer, o banco libera sozinho. Não é reentrante (o mesmo processo pedindo o mesmo nome recebe `null`).

## Agendador

Uma linha no cron do servidor, com o usuário da aplicação:

```
* * * * * cd /var/www/app && php scripts/schedule-run.php >> /dev/null 2>&1
```

As tarefas ficam em `schedule.php`, na raiz:

```php
return function (Schedule $schedule): void {
    $schedule->call('cache:prune', fn () => Cache::pruneExpired())->hourly();
    $schedule->call('reports:daily', fn () => (new ReportService())->closeDay())->dailyAt('23:55');
    $schedule->job(new GenerateReportJob(['kind' => 'weekly']), 'reports')->cron('0 7 * * 1');
};
```

- Frequências: `everyMinute`, `everyFiveMinutes`, `everyFifteenMinutes`, `hourly`, `hourlyAt(m)`, `daily`, `dailyAt('HH:MM')`, `weekly` (domingo 0h), `monthly`, `cron('m h dom mon dow')`. Horários no fuso de `date.timezone`.
- Cada tarefa roda dentro de `Lock::attempt('schedule:<nome>')`: a execução do minuto seguinte é pulada se a anterior ainda estiver rodando, inclusive com o mesmo cron em dois servidores. `->allowOverlapping()` desliga isso.
- A falha de uma tarefa vai para o log e não impede as outras. Tarefa pesada: use `->job(...)` e deixe o worker rodar.
- `php scripts/schedule-list.php` mostra as tarefas e a próxima execução de cada uma.
- No Docker de dev, o serviço `scheduler` roda `scripts/schedule-work.php`, que chama o `schedule-run.php` a cada minuto.

Tarefas do core: `cache:prune` (de hora em hora), `queue:prune-failed` (falhos com mais de 30 dias, às 3h10), `jwt:prune` (refresh tokens e denylist do JWT vencidos, às 3h20) e `uploads:stale` (uploads interrompidos, a cada 15 minutos).

## Redis

Com `CACHE_DRIVER`, `QUEUE_DRIVER` e/ou `LOCK_DRIVER` em `redis`, a área passa a usar o Redis sem mudar o código que chama `Cache::`, `Queue::` ou `Lock::`. Precisa da extensão **phpredis** (`pecl install redis`, já na imagem do Docker) e de um Redis 6 ou superior.

| `.env` | Config | Padrão |
|---|---|---|
| `REDIS_HOST` / `REDIS_PORT` | `redis.host` / `redis.port` | `127.0.0.1` / `6379` |
| `REDIS_PASSWORD` | `redis.password` | vazio |
| `REDIS_PREFIX` | `redis.prefix` | `app:` (todas as chaves; duas aplicações num Redis) |
| `REDIS_CACHE_DB` | `redis.databases.cache` | `1` |
| `REDIS_QUEUE_DB` | `redis.databases.queue` | `0` |
| `REDIS_LOCK_DB` | `redis.databases.lock` | `0` |

Cache e fila ficam em bancos lógicos diferentes de propósito: um `FLUSHDB` no banco do cache nunca apaga jobs.

| Área | Como fica no Redis |
|---|---|
| Cache | `GET`, `SET EX`, `SET NX EX` (o `add`), `INCRBY`, `DEL`. O Redis expira as chaves sozinho; `cache:prune` não faz nada. |
| Lock | `SET lock:<nome> <token> NX PX <ttl>`, liberado por Lua só se o token ainda for o dono. O TTL vale de verdade: um processo que morre segurando o lock libera quando ele vence (padrão 300 s no `Lock::attempt`, `->lockFor()` no agendador). |
| Fila | lista `queues:<fila>`, sorted sets `:delayed` e `:reserved`, reserva e devolução em scripts Lua atômicos, no modelo do Laravel. A reserva vencida (`queue.retry_after`) volta para a fila na próxima reserva. |
| Worker | espera com `BLPOP` nas listas `queues:<fila>:notify`, numa conexão só dele: o `push` acorda o worker na hora, como o `LISTEN` do Postgres. Job atrasado é pego no fim do `--sleep`. |

Continuam **no banco**, qualquer que seja o driver: `failed_jobs` (falha precisa ser durável e consultável) e a espera do `push` pelo commit da transação do banco (`afterCommit`), para o worker nunca procurar uma linha que ainda não foi gravada.

No Docker de dev: `docker compose --profile redis up -d` sobe o `redis:7-alpine` (porta `6381` fora do Docker), e no `.env` use `REDIS_HOST=redis`. Confira com `php scripts/doctor.php`, que testa a extensão e faz um `PING` em cada uso configurado.

Cuidados no Redis:

- A fila no Redis não sobrevive a perder o Redis: configure persistência (`appendonly yes`, como no compose) se os jobs não puderem se perder.
- `maxmemory-policy` precisa ser `noeviction` no banco da fila. Com uma política de despejo, o Redis pode apagar jobs para liberar memória. Se o cache e a fila dividirem a instância, prefira duas instâncias ou deixe o cache com TTL em tudo.
- Trocar o driver da fila com jobs pendentes não migra os jobs: esvazie a fila antiga antes (rode o worker até `Queue::size()` zerar).

## Supervisor

`/etc/supervisor/conf.d/app-worker.conf`:

```ini
[program:app-worker]
command=php /var/www/app/scripts/queue-work.php --queue=default,emails,files --max-time=3600
directory=/var/www/app
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopsignal=TERM
; maior que o maior $timeout de job, para o worker terminar o job antes de ser morto
stopwaitsecs=180
redirect_stderr=true
stdout_logfile=/var/log/app-worker.log
```

```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

## systemd

`/etc/systemd/system/app-worker@.service`:

```ini
[Unit]
Description=Worker da fila (%i)
After=network.target mysql.service postgresql.service

[Service]
User=www-data
WorkingDirectory=/var/www/app
ExecStart=/usr/bin/php scripts/queue-work.php --queue=default,emails,files --max-time=3600
Restart=always
RestartSec=1
KillSignal=SIGTERM
# maior que o maior $timeout de job
TimeoutStopSec=180

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now app-worker@1 app-worker@2
```

## Deploy

1. Envie o código novo.
2. `php scripts/migrate.php`
3. `php scripts/queue-restart.php` (workers antigos continuam com o código antigo em memória até sair)
4. `php scripts/doctor.php`

## Cuidados

- `queue.retry_after` precisa ser **maior** que o `$timeout` de qualquer job. Senão, um job lento ainda rodando é entregue a outro worker.
- O `LISTEN` do Postgres precisa de uma conexão dedicada e **não funciona atrás do PgBouncer em modo transaction**. Nesse caso o worker ainda funciona, mas só acorda pelo `--sleep`.
- `failed_jobs` guarda o payload do job. Não coloque senha nem token nos dados do job; passe identificadores.
- O e-mail pela fila guarda a mensagem montada (com o HTML) no payload até ser enviado.
