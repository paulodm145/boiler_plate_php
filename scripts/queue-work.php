<?php

declare(strict_types=1);

/*
 * Worker da fila, para rodar sob Supervisor/systemd:
 *
 *     php scripts/queue-work.php --queue=high,default --sleep=3 --max-jobs=500 --max-time=3600 --memory=128
 *
 * SIGTERM/SIGINT/SIGQUIT: termina o job atual e sai com 0. Sai sozinho em
 * --max-jobs, --max-time, --memory ou depois de scripts/queue-restart.php,
 * para o supervisor subir um processo novo (com o codigo novo).
 */

use App\Queue\Worker;
use App\Queue\WorkerOptions;

require __DIR__ . '/bootstrap.php';

try {
    $options = WorkerOptions::fromArgv(array_slice($argv, 1));
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    fwrite(STDERR, "Uso: php scripts/queue-work.php [--queue=default] [--sleep=3] [--max-jobs=0] [--max-time=0] [--memory=128]\n");
    exit(2);
}

if (!function_exists('pcntl_signal')) {
    fwrite(STDERR, "A extensao pcntl e necessaria para o worker (encerramento gracioso e timeout dos jobs).\n");
    exit(2);
}

$worker = new Worker($options);

pcntl_async_signals(true);
foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
    pcntl_signal($signal, static fn () => $worker->stop());
}

echo 'Worker ' . getmypid() . ' atendendo: ' . implode(', ', $options->queues) . "\n";

exit($worker->run());
