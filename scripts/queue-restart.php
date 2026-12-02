<?php

declare(strict_types=1);

/*
 * Pede aos workers que saiam depois do job atual (rodar no deploy). O
 * supervisor sobe processos novos, que carregam o codigo novo.
 */

use App\Cache\Cache;

require __DIR__ . '/bootstrap.php';

Cache::put('queue:restart', microtime(true));

echo "Sinal de reinicio enviado; os workers saem depois do job atual.\n";
