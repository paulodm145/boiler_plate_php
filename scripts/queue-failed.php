<?php

declare(strict_types=1);

/* Lista os jobs que falharam: uuid, fila, quando, classe e primeira linha do erro. */

use App\Queue\Queue;
use App\Queue\ReservedJob;

require __DIR__ . '/bootstrap.php';

$failed = Queue::failed();

if ($failed === []) {
    echo "Nenhum job falho.\n";
    exit(0);
}

foreach ($failed as $row) {
    $class = (new ReservedJob('0', (string) $row['queue'], (string) $row['payload'], 0, '0'))->jobClass();
    $error = strtok((string) $row['exception'], "\n");

    echo implode('  ', [$row['uuid'], $row['queue'], $row['failed_at'] . ' UTC', $class !== '' ? $class : '?', $error]) . "\n";
}

echo count($failed) . " job(s) falho(s).\n";
