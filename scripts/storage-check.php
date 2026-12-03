<?php

declare(strict_types=1);

/*
 * Testa o acesso aos discos: grava, confere, le, move e apaga um arquivo em
 * .healthcheck/ de cada disco.
 *
 *     php scripts/storage-check.php            # discos configurados (local + remotos com bucket/pasta)
 *     php scripts/storage-check.php s3 google  # so estes
 *
 * Sai com 1 se algum falhar. Nada de credencial na saida.
 */

use App\Helpers\Uuid;
use App\Storage\Storage;

require __DIR__ . '/bootstrap.php';

$names = array_slice($argv, 1);

if ($names === []) {
    foreach ((array) config('filesystems.disks', []) as $name => $disk) {
        $driver = (string) ($disk['driver'] ?? '');
        $configured = $driver === 'local'
            || ($driver === 's3' && (string) ($disk['bucket'] ?? '') !== '')
            || ($driver === 'google' && (string) ($disk['folder_id'] ?? '') !== '');

        if ($configured) {
            $names[] = (string) $name;
        }
    }
}

$failed = false;

foreach ($names as $name) {
    $started = microtime(true);
    $path = '.healthcheck/' . Uuid::v4() . '.txt';
    $moved = '.healthcheck/' . Uuid::v4() . '-movido.txt';
    $content = 'storage-check ' . gmdate('c') . ' ' . bin2hex(random_bytes(8));
    $local = tempnam(sys_get_temp_dir(), 'check');
    file_put_contents($local, $content);
    $step = 'disco';

    try {
        $disk = Storage::disk($name);
        $step = 'put';
        $disk->put($path, $local, ['mime' => 'text/plain']);
        $step = 'size';

        if ($disk->size($path) !== strlen($content)) {
            throw new RuntimeException('tamanho diferente do enviado');
        }

        $step = 'download';
        $copy = $disk->download($path);
        $same = $copy !== null && file_get_contents($copy) === $content;
        @unlink((string) $copy);

        if (!$same) {
            throw new RuntimeException('conteudo baixado diferente do enviado');
        }

        $step = 'move';

        if (!$disk->move($path, $moved) || $disk->exists($path)) {
            throw new RuntimeException('move nao trocou o caminho');
        }

        $step = 'delete';
        $disk->delete($moved);
        $disk->deleteDirectory('.healthcheck');

        if ($disk->exists($moved)) {
            throw new RuntimeException('arquivo continua la depois do delete');
        }

        printf("OK     %-12s %d ms\n", $name, (int) ((microtime(true) - $started) * 1000));
    } catch (Throwable $failure) {
        $failed = true;
        printf("FALHA  %-12s em %s: %s\n", $name, $step, $failure->getMessage());
    } finally {
        @unlink($local);
    }
}

exit($failed ? 1 : 0);
