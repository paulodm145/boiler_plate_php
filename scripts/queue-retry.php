<?php

declare(strict_types=1);

/* Devolve um job falho (pelo uuid) ou todos (all) para a fila, com tentativas zeradas. */

use App\Queue\Queue;

require __DIR__ . '/bootstrap.php';

$target = $argv[1] ?? '';

if ($target === '') {
    fwrite(STDERR, "Uso: php scripts/queue-retry.php <uuid|all>\n");
    exit(2);
}

$count = Queue::retry($target);

if ($count === 0 && $target !== 'all') {
    fwrite(STDERR, "Job falho {$target} nao encontrado.\n");
    exit(1);
}

echo "{$count} job(s) devolvido(s) para a fila.\n";
