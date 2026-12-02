<?php

declare(strict_types=1);

/* Apaga um job falho pelo uuid, sem rodar de novo. */

use App\Queue\Queue;

require __DIR__ . '/bootstrap.php';

$uuid = $argv[1] ?? '';

if ($uuid === '') {
    fwrite(STDERR, "Uso: php scripts/queue-forget.php <uuid>\n");
    exit(2);
}

if (!Queue::forgetFailed($uuid)) {
    fwrite(STDERR, "Job falho {$uuid} nao encontrado.\n");
    exit(1);
}

echo "Job falho {$uuid} apagado.\n";
