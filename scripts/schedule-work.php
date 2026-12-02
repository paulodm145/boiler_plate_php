<?php

declare(strict_types=1);

/*
 * Agendador em loop, rodando scripts/schedule-run.php no inicio de cada minuto.
 * So para o dev no Docker (servico scheduler); em producao use o cron.
 */

$php = PHP_BINARY;
$script = __DIR__ . '/schedule-run.php';
$stop = false;

if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
        pcntl_signal($signal, static function () use (&$stop): void {
            $stop = true;
        });
    }
}

echo "Agendador rodando a cada minuto (Ctrl+C para sair).\n";

while (!$stop) {
    // Dorme ate o proximo minuto cheio, acordando a cada segundo para ver o sinal.
    $wakeAt = (intdiv(time(), 60) + 1) * 60;

    while (!$stop && time() < $wakeAt) {
        sleep(1);
    }

    if ($stop) {
        break;
    }

    passthru(escapeshellarg($php) . ' ' . escapeshellarg($script));
}
