<?php

declare(strict_types=1);

use App\Storage\Disk;

/**
 * Casos que todo Disk cumpre (local, S3, Google Drive). $makeDisk() devolve um
 * disco vazio. Um Adapter novo so entra se passar aqui (ADR 0002, regra 8).
 */
function diskContract(string $label, callable $makeDisk): void
{
    $localFile = static function (string $content): string {
        $file = tempnam(sys_get_temp_dir(), 'disk');
        file_put_contents($file, $content);

        return $file;
    };

    $read = static function (Disk $disk, string $path): ?string {
        $stream = fopen('php://memory', 'w+b');
        $found = $disk->writeTo($path, $stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return $found ? $content : null;
    };

    it("{$label}: put, exists, size e writeTo devolvem o mesmo conteudo, inclusive binario", function () use ($makeDisk, $localFile, $read): void {
        /** @var Disk $disk */
        $disk = $makeDisk();
        $content = "cabecalho\0" . random_bytes(2048) . "\xff\xfe fim";
        $disk->put('docs/2026/12/a.bin', $localFile($content), ['mime' => 'application/octet-stream']);

        assertTrue($disk->exists('docs/2026/12/a.bin'));
        assertSame(strlen($content), $disk->size('docs/2026/12/a.bin'));
        assertSame($content, $read($disk, 'docs/2026/12/a.bin'));
    });

    it("{$label}: put sobrescreve e o arquivo local continua no lugar", function () use ($makeDisk, $localFile, $read): void {
        $disk = $makeDisk();
        $first = $localFile('primeiro');
        $disk->put('a.txt', $first);
        $disk->put('a.txt', $localFile('segundo, maior'));

        assertSame('segundo, maior', $read($disk, 'a.txt'));
        assertTrue(is_file($first), 'origem local nao e apagada');
    });

    it("{$label}: arquivo vazio e nome com acento e espaco", function () use ($makeDisk, $localFile, $read): void {
        $disk = $makeDisk();
        $disk->put('vazio.txt', $localFile(''));
        $disk->put('pasta/relatório final.pdf', $localFile('pdf'));

        assertSame(0, $disk->size('vazio.txt'));
        assertSame('', $read($disk, 'vazio.txt'));
        assertSame('pdf', $read($disk, 'pasta/relatório final.pdf'));
    });

    it("{$label}: arquivo inexistente nao e excecao", function () use ($makeDisk, $read): void {
        $disk = $makeDisk();

        assertFalse($disk->exists('nao/existe.txt'));
        assertSame(null, $disk->size('nao/existe.txt'));
        assertSame(null, $read($disk, 'nao/existe.txt'));
        assertSame(null, $disk->download('nao/existe.txt'));
        $disk->delete('nao/existe.txt');
        $disk->deleteDirectory('nao');
        assertFalse($disk->move('nao/existe.txt', 'outro.txt'));
    });

    it("{$label}: download devolve um arquivo local temporario com o conteudo", function () use ($makeDisk, $localFile): void {
        $disk = $makeDisk();
        $disk->put('x/y.txt', $localFile('conteudo baixado'));
        $local = $disk->download('x/y.txt');

        try {
            assertTrue(is_string($local) && is_file($local));
            assertSame('conteudo baixado', file_get_contents($local));
        } finally {
            if (is_string($local)) {
                @unlink($local);
            }
        }
    });

    it("{$label}: delete apaga e move troca o caminho", function () use ($makeDisk, $localFile, $read): void {
        $disk = $makeDisk();
        $disk->put('a/1.txt', $localFile('um'));
        $disk->put('a/2.txt', $localFile('dois'));

        $disk->delete('a/1.txt');
        assertFalse($disk->exists('a/1.txt'));

        assertTrue($disk->move('a/2.txt', 'b/c/2.txt'));
        assertFalse($disk->exists('a/2.txt'));
        assertSame('dois', $read($disk, 'b/c/2.txt'));
    });

    it("{$label}: deleteDirectory apaga a pasta inteira e deixa as vizinhas", function () use ($makeDisk, $localFile): void {
        $disk = $makeDisk();
        $disk->put('apagar/1.txt', $localFile('1'));
        $disk->put('apagar/sub/2.txt', $localFile('2'));
        $disk->put('apagar-nao/3.txt', $localFile('3'));
        $disk->put('fica/4.txt', $localFile('4'));

        $disk->deleteDirectory('apagar');

        assertFalse($disk->exists('apagar/1.txt'));
        assertFalse($disk->exists('apagar/sub/2.txt'));
        assertTrue($disk->exists('apagar-nao/3.txt'), 'prefixo parecido nao e a mesma pasta');
        assertTrue($disk->exists('fica/4.txt'));
    });

    it("{$label}: caminho inseguro e recusado em toda operacao", function () use ($makeDisk, $localFile): void {
        $disk = $makeDisk();
        $file = $localFile('x');

        foreach (['../fora.txt', '/abs.txt', 'a//b.txt', "a\0b", 'a\\b.txt', ''] as $path) {
            assertThrowsClass(InvalidArgumentException::class, fn () => $disk->put($path, $file), 'put ' . json_encode($path));
            assertThrowsClass(InvalidArgumentException::class, fn () => $disk->exists($path), 'exists ' . json_encode($path));
            assertThrowsClass(InvalidArgumentException::class, fn () => $disk->delete($path), 'delete ' . json_encode($path));
        }

        assertThrowsClass(InvalidArgumentException::class, fn () => $disk->move('a.txt', '../b.txt'));
        assertThrowsClass(InvalidArgumentException::class, fn () => $disk->deleteDirectory('../'));
    });
}
