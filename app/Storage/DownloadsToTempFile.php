<?php

namespace App\Storage;

use Throwable;

/** download() de disco remoto: writeTo() num arquivo temporario. */
trait DownloadsToTempFile
{
    public function download(string $path): ?string
    {
        $local = tempnam(sys_get_temp_dir(), 'disk');
        $stream = $local === false ? false : fopen($local, 'wb');

        if ($stream === false) {
            throw new StorageException('Nao foi possivel criar o arquivo temporario.');
        }

        try {
            $found = $this->writeTo($path, $stream);
        } catch (Throwable $failure) {
            fclose($stream);
            @unlink($local);
            throw $failure;
        }

        fclose($stream);

        if (!$found) {
            @unlink($local);

            return null;
        }

        return $local;
    }
}
