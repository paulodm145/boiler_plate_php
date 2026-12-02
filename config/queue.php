<?php

use App\Core\Env;

return [
    // database (tabela jobs; SKIP LOCKED nos dois bancos, NOTIFY no Postgres) ou redis (ainda nao implementado).
    'driver' => strtolower(trim((string) Env::get('QUEUE_DRIVER', 'database'))) ?: 'database',
    // Segundos ate uma reserva ser considerada perdida (worker morto). Maior que o timeout de qualquer job.
    'retry_after' => max(1, (int) (Env::get('QUEUE_RETRY_AFTER', '90') ?: 90)),
];
