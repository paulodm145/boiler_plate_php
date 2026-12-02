# Monitoramento por CLI de filas, workers, agendador, cache e locks (design)

Data: 2026-12-02. Depende de `2026-12-02-filas-cache-agendamento-design.md` e `2026-12-02-drivers-e-redis-design.md`. O painel visual no `/admin` é a spec seguinte e **reaproveita a camada de coleta definida aqui**.

## Intenção

Responder pelo terminal, em segundos, às perguntas de quem opera o sistema:
- Os workers estão vivos? O que cada um está fazendo agora?
- A fila está andando ou acumulando? Qual o job pendente mais antigo?
- Quantos jobs falharam na última hora, de qual classe e por quê?
- O agendador rodou? Alguma tarefa falhou ou está atrasada?
- O cache está saudável? Quem está segurando um lock?

E dar a ferramentas externas (cron de alerta, Zabbix, Uptime Kuma, Nagios) um comando com **código de saída** e **saída JSON** para alertar sem abrir o servidor.

## Arquitetura: coleta separada da exibição

```
 scripts/*.php (CLI)              /admin/monitor (spec seguinte)
        │                                   │
        └────────────┬──────────────────────┘
                     ▼
         App\Monitoring\*Monitor          serviços de leitura, devolvem DTOs readonly
                     │
     ┌───────────────┼──────────────────────┐
     ▼               ▼                      ▼
 Inspectors     tabelas de telemetria    FailedJobRepository
 (contratos,    (queue_workers,           (já existe na spec de filas)
  um Adapter    queue_metrics,
  por backend)  schedule_runs)
```

- **CLI e painel não fazem consulta própria.** Os dois chamam os mesmos `*Monitor` e só mudam a formatação (tabela no terminal, JSON, HTML). Isso segue a tabela de camadas do CLAUDE.md: o script é a "controller" do terminal.
- **Inspectors são contratos separados dos drivers** (Interface Segregation): o worker não precisa saber listar estatísticas, e o monitor não precisa saber reservar job. Cada backend implementa os dois.
- **Telemetria sempre no banco**, qualquer que seja o `QUEUE_DRIVER`/`CACHE_DRIVER`, pelo mesmo motivo do `failed_jobs`: precisa ser durável e consultável por período.

## Contratos de inspeção

```php
namespace App\Queue;

interface QueueInspector
{
    /** @return QueueStats para cada fila conhecida (com jobs ou citada em QUEUE_MONITORED). */
    public function stats(array $queues): array;
}

final class QueueStats
{
    public function __construct(
        public readonly string $queue,
        public readonly int $pending,                 // disponíveis agora
        public readonly int $delayed,                 // available_at no futuro
        public readonly int $reserved,                // em execução (reserva válida)
        public readonly int $expiredReservations,     // reserva vencida: worker provavelmente morreu
        public readonly ?int $oldestPendingAgeSeconds,
    ) {}
}
```

```php
namespace App\Cache;

interface CacheInspector
{
    public function stats(): CacheStats;
}

final class CacheStats
{
    public function __construct(
        public readonly string $driver,            // database:pgsql, database:mysql, redis
        public readonly int $entries,
        public readonly ?int $expiredNotPruned,    // null onde não se aplica (Redis expira sozinho)
        public readonly ?int $approximateBytes,    // pg_total_relation_size, data_length do information_schema, used_memory do Redis
    ) {}
}
```

```php
namespace App\Lock;

interface LockInspector
{
    /** @return list<HeldLock> */
    public function held(): array;
}

final class HeldLock
{
    public function __construct(
        public readonly string $name,          // no Postgres só o hash (advisory lock guarda número); o nome vem do registro abaixo
        public readonly ?string $holder,       // pid da sessão no banco, ou token no Redis
        public readonly ?int $heldForSeconds,
    ) {}
}
```

- Postgres: `pg_locks WHERE locktype = 'advisory'` com `pg_stat_activity` (pid, `backend_start`). Como o advisory lock guarda só o hash, o `Lock` grava `lock_name → hash` em memória e, para o monitor, numa tabela leve `held_locks` (nome, hash, pid, adquirido em) apagada no `release`. Ver decisão no fim.
- MySQL 8: `performance_schema.metadata_locks WHERE OBJECT_TYPE = 'USER LEVEL LOCK'` (o nome vem completo) com `performance_schema.threads`.
- Redis (futuro): `SCAN` no prefixo de locks + `PTTL`.

## Tabelas de telemetria (migrations 010 a 012)

### `queue_workers`: batimento dos workers

| coluna | uso |
|---|---|
| `worker_id` CHAR(36) PK | uuid gerado no início do processo |
| `hostname`, `pid` | onde está rodando |
| `queues` | filas que atende, na ordem |
| `status` | `idle`, `busy`, `stopping` |
| `current_job_uuid`, `current_job_class`, `current_job_started_at` | o que está fazendo |
| `processed`, `failed`, `released` | contadores desde o início |
| `memory_mb` | `memory_get_usage(true)` |
| `started_at`, `last_heartbeat_at` | vida do processo |

- O worker grava ao iniciar, a cada troca de estado (pegou job, terminou job) e, parado, **no máximo a cada `QUEUE_HEARTBEAT` segundos** (padrão 10). Ao sair normalmente, apaga a própria linha.
- Worker com `last_heartbeat_at` mais velho que `3 × QUEUE_HEARTBEAT` aparece como **sem sinal**. Linhas sem sinal há mais de 1 dia são removidas pelo agendador (`monitor:prune`).
- Falha ao gravar o batimento **nunca derruba o worker**: vira `Logger::warning` e o loop segue.

### `queue_metrics`: vazão por minuto

`(queue, bucket_minute)` único, com `processed`, `failed`, `released`, `runtime_total_ms`, `runtime_max_ms`, `wait_total_ms` (tempo entre `available_at` e o início da execução).

- O worker **acumula em memória** e grava junto com o batimento (um upsert por fila por minuto), não um upsert por job.
- Retenção: `MONITOR_METRICS_DAYS` (padrão 14), apagada pelo `monitor:prune`.

### `schedule_runs`: histórico do agendador

`id`, `task`, `started_at`, `finished_at`, `duration_ms`, `status` (`ran`, `failed`, `skipped_overlap`), `error` (primeira linha da exceção, sem stack), `hostname`.

- O `ScheduleRunner` grava cada execução. Retenção: `MONITOR_SCHEDULE_DAYS` (padrão 30).
- O próprio `schedule-run.php` grava a chave de cache `monitor:scheduler:tick` com o horário, para detectar cron parado mesmo sem tarefa devida no minuto.

## Contadores de acerto do cache (opcional)

`CACHE_STATS=true` liga contadores de `hit`, `miss` e `write`. A fachada conta **em memória no processo** e grava uma vez no fim (`register_shutdown_function` no web, a cada batimento no worker), com `Cache::increment` em chaves por hora (`monitor:cache:hits:2026120214`). Desligado por padrão, porque cada request passa a fazer uma escrita a mais.

## Serviços de leitura (`App\Monitoring`)

| Serviço | Devolve |
|---|---|
| `QueueMonitor` | `QueueStats` por fila, vazão e falhas por janela (`last(minutes: 60)`), latência média e máxima |
| `WorkerMonitor` | lista de `WorkerStatus` (com `isStale()`), totais por estado |
| `FailedJobMonitor` | falhos por classe e por exceção na janela, último erro de cada classe |
| `ScheduleMonitor` | por tarefa: última execução, status, duração, próxima execução, `isOverdue()`; idade do último tick |
| `CacheMonitor` | `CacheStats` e taxa de acerto (se `CACHE_STATS`) |
| `LockMonitor` | `HeldLock` com tempo segurado |
| `HealthMonitor` | lista de `HealthCheck` (`name`, `status` ok/warning/critical, `message`, `value`) a partir dos limites da config |

Todos devolvem objetos readonly com `toArray()` (para o `--json` e para o painel).

## Comandos

Todos em `scripts/`, usando `scripts/bootstrap.php`, com `--json` e `--help`. Saída em tabela de texto simples (sem cores quando a saída não é um terminal, `posix_isatty(STDOUT)`).

| Comando | O que mostra / faz |
|---|---|
| `monitor.php [--watch=N]` | Painel de uma tela: workers (vivos, ocupados, sem sinal), filas (pendentes, atrasados, reservados, mais antigo), falhas na última hora, agendador (último tick, tarefas com falha ou atrasadas), cache, locks. `--watch` redesenha a cada N segundos até Ctrl+C. |
| `queue-stats.php [--queue=a,b] [--last=60]` | Por fila: contagens, vazão por minuto, tempo médio de espera e de execução na janela. |
| `queue-workers.php [--all]` | Workers com host, pid, filas, estado, job atual e há quanto tempo, memória, contadores, último batimento. `--all` inclui os sem sinal. |
| `queue-failed.php [--since=24h] [--class=X] [--group]` | (já previsto) ganha filtros e `--group` (contagem por classe e mensagem). |
| `queue-failed-show.php <uuid>` | Exceção completa e payload **redigido** (mesma redação do `Logger`). |
| `queue-retry.php`, `queue-forget.php` | (já previstos) |
| `schedule-status.php` | Por tarefa: expressão, última execução, status, duração, próxima, marcação de atrasada. Mais o último tick do cron. |
| `schedule-history.php [--task=X] [--limit=50]` | Execuções recentes de `schedule_runs`. |
| `cache-stats.php` | `CacheStats` e taxa de acerto por hora (se ligada). |
| `cache-forget.php <key>` | Apaga uma chave (com o prefixo aplicado). |
| `cache-clear.php --force` | Esvazia **só o cache** (tabela `cache` ou o banco lógico de cache no Redis). Sem `--force`, só diz quantas chaves seriam apagadas. |
| `lock-list.php` | Locks segurados, dono e há quanto tempo. |
| `health-check.php [--json]` | Checagens com limites, saída em uma linha por checagem e **código de saída Nagios: 0 ok, 1 warning, 2 critical, 3 unknown**. |

`doctor.php` (spec de filas) continua sendo a checagem **estática** de instalação; `health-check.php` é a checagem **de runtime**.

### Checagens do `health-check.php`

Limites em `config/monitoring.php` (o único lugar que lê as variáveis `MONITOR_*` do `.env`; o `HealthMonitor` recebe os limites via `config('monitoring.*')`):

| Checagem | Warning | Critical |
|---|---|---|
| Banco responde (`SELECT 1`) | | falhou |
| Redis responde (só se algum driver usa Redis) | | falhou |
| Workers vivos | `< MONITOR_MIN_WORKERS` | 0 |
| Job pendente mais antigo | `> MONITOR_QUEUE_AGE_WARN` (120 s) | `> MONITOR_QUEUE_AGE_CRIT` (600 s) |
| Reservas vencidas | `> 0` | |
| Falhas na última hora | `> MONITOR_FAILED_WARN` (1) | `> MONITOR_FAILED_CRIT` (20) |
| Tick do agendador | `> 3 min` | `> 10 min` |
| Tarefa agendada com última execução `failed` | qualquer | |
| Worker com memória perto do `--memory` | `> 90%` | |

Uso típico: `*/5 * * * * php scripts/health-check.php || <envia alerta>`, ou o `--json` lido por uma ferramenta externa.

## Segurança e LGPD

- Payload e exceção só aparecem no `queue-failed-show.php`, passando pela redação do `Logger` (chaves `password`, `token`, `secret`... em qualquer profundidade). Nenhum outro comando mostra payload.
- `--json` segue a mesma regra.
- `cache-clear.php` exige `--force`; nenhum comando apaga fila, `failed_jobs` ou telemetria sem flag explícita.
- Os comandos só leem a configuração e o banco; não abrem porta nem expõem HTTP (isso é do painel, com login).

## Testes

- `*Monitor` testados com dados semeados nas tabelas, nos dois bancos.
- Inspectors entram nos testes de contrato (`scripts/tests/contracts/`), para o Redis herdar.
- `HealthMonitor` testado com relógio injetado e limites da config de teste (cada linha da tabela de checagens tem um caso).
- Formatação dos comandos: só um teste de fumaça por script (roda com `--json` e decodifica).

## Não-objetivos

- Painel visual (próxima spec).
- Exportador Prometheus/OpenMetrics (fica fácil depois, a partir do `toArray()`).
- Envio de alerta pelo próprio boilerplate (e-mail, Slack). O `health-check.php` só devolve o código de saída.
- Liberar lock de outra sessão à força no banco (exigiria `pg_terminate_backend`/`KILL`).
- Tracing por job ou APM.

## Decisões do Claude (confira ao ler)

- Telemetria (`queue_workers`, `queue_metrics`, `schedule_runs`) sempre no banco, mesmo com Redis.
- Batimento e métricas gravados em lote, com intervalo, para o monitoramento não pesar na fila.
- Inspectors como contratos separados dos drivers.
- Tabela `held_locks` só para dar nome aos advisory locks do Postgres (o MySQL e o Redis já guardam o nome). Alternativa: mostrar só o hash no Postgres e dispensar a tabela.
- Contadores de acerto do cache desligados por padrão.
- Código de saída no padrão Nagios no `health-check.php`.
- Comandos continuam um arquivo por script. Com mais de 20 scripts, um ponto de entrada único (`scripts/console.php queue:stats`) passa a valer a pena; fica como sugestão para uma spec à parte.
