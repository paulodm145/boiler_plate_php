<?php

namespace App\Storage;

use App\Queue\Job;
use App\Queue\Queue;
use InvalidArgumentException;

/**
 * Copia um arquivo de um disco para outro no worker (fila "files") e apaga a
 * origem. Usado pelo UploadService com async: true: o arquivo fica no disco de
 * passagem ate aqui. Idempotente: se a origem ja sumiu e o destino tem o
 * arquivo, termina sem erro.
 *
 * data: from, to, path, mime?, then? = ['job' => Classe, 'data' => [...], 'queue' => 'default']
 * ("then" e enfileirado depois da copia, para o projeto marcar a linha como pronta).
 * So nomes de disco e caminho: nenhuma credencial no payload (ADR 0002, regra 5).
 */
final class TransferFileJob extends Job
{
    public const QUEUE = 'files';

    public int $tries = 5;
    public array $backoff = [10, 60, 300, 900];
    // Arquivo grande em rede lenta: suba junto com queue.retry_after (sempre maior que o timeout).
    public int $timeout = 80;

    public function handle(): void
    {
        $data = $this->data();
        $path = (string) ($data['path'] ?? '');
        StoragePath::assertSafe($path);
        self::assertFollowUp($data['then'] ?? null);

        $source = Storage::disk((string) $data['from']);
        $target = Storage::disk((string) $data['to']);
        $local = $source->download($path);

        if ($local === null) {
            if (!$target->exists($path)) {
                throw new StorageException('Arquivo "' . $path . '" nao esta na origem nem no destino.');
            }
        } else {
            try {
                $target->put($path, $local, isset($data['mime']) ? ['mime' => (string) $data['mime']] : []);
            } finally {
                @unlink($local);
            }

            $source->delete($path);
        }

        $then = $data['then'] ?? null;

        if (is_array($then)) {
            $class = $then['job'];
            Queue::push(new $class((array) ($then['data'] ?? [])), (string) ($then['queue'] ?? 'default'));
        }
    }

    /** "then" precisa ser ['job' => subclasse de Job, 'data' => array]. */
    public static function assertFollowUp(mixed $then): void
    {
        if ($then === null) {
            return;
        }

        if (!is_array($then) || !is_string($then['job'] ?? null) || !is_subclass_of($then['job'], Job::class) || !is_array($then['data'] ?? [])) {
            throw new InvalidArgumentException('then precisa ser [\'job\' => classe que estende App\Queue\Job, \'data\' => array].');
        }
    }
}
