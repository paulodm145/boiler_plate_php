<?php

declare(strict_types=1);

/*
 * Copia arquivos de um disco para outro (migracao). Nao apaga a origem e nao
 * mexe nas linhas do banco: depois de conferir, atualize a coluna do disco.
 *
 *     php scripts/storage-copy.php --from=local --to=s3 [--prefix=contratos] [--dry-run]
 *     mysql ... -N -e "SELECT path FROM documents" | php scripts/storage-copy.php --from=s3 --to=google
 *
 * Origem local: percorre a pasta (ou --prefix). Outra origem: um caminho por
 * linha na entrada padrao. Arquivo que ja existe no destino com o mesmo tamanho
 * e pulado, entao da para rodar de novo depois de uma falha.
 */

use App\Storage\LocalDisk;
use App\Storage\Storage;
use App\Storage\StoragePath;

require __DIR__ . '/bootstrap.php';

$options = getopt('', ['from:', 'to:', 'prefix::', 'dry-run']);
$from = (string) ($options['from'] ?? '');
$to = (string) ($options['to'] ?? '');

if ($from === '' || $to === '' || $from === $to) {
    fwrite(STDERR, "Uso: php scripts/storage-copy.php --from=<disco> --to=<disco> [--prefix=pasta] [--dry-run]\n");
    exit(2);
}

$source = Storage::disk($from);
$target = Storage::disk($to);
$dryRun = isset($options['dry-run']);
$prefix = trim((string) ($options['prefix'] ?? ''), '/');

if ($source instanceof LocalDisk) {
    $paths = $source->files($prefix);
} else {
    $paths = (static function (): Generator {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);

            if ($line !== '') {
                yield $line;
            }
        }
    })();
}

$copied = $skipped = $errors = 0;

foreach ($paths as $path) {
    try {
        StoragePath::assertSafe($path);
        $size = $source->size($path);

        if ($size === null) {
            throw new RuntimeException('nao existe na origem');
        }

        if ($target->size($path) === $size) {
            $skipped++;
            continue;
        }

        if (!$dryRun) {
            $local = $source->download($path);

            try {
                $target->put($path, (string) $local);
            } finally {
                @unlink((string) $local);
            }
        }

        $copied++;
        echo ($dryRun ? 'copiaria ' : 'copiado  ') . $path . "\n";
    } catch (Throwable $failure) {
        $errors++;
        fwrite(STDERR, 'ERRO     ' . $path . ': ' . $failure->getMessage() . "\n");
    }
}

printf("%d copiado(s)%s, %d ja no destino, %d erro(s).\n", $copied, $dryRun ? ' (simulacao)' : '', $skipped, $errors);
exit($errors > 0 ? 1 : 0);
