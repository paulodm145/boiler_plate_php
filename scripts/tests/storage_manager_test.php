<?php

declare(strict_types=1);

use App\Core\Config;
use App\Storage\LocalDisk;
use App\Storage\LocalPaths;
use App\Storage\Storage;
use App\Storage\StorageManager;

echo "\nStorage (manager e disco local)\n";

diskContract('LocalDisk', fn () => new LocalDisk(tempDir()));

it('LocalDisk implementa LocalPaths e nao TemporaryUrls', function (): void {
    $disk = new LocalDisk(tempDir());

    assertTrue($disk instanceof LocalPaths);
    assertFalse($disk instanceof App\Storage\TemporaryUrls);
});

it('StorageManager cria o disco pelo nome da config e guarda um por nome', function (): void {
    $root = tempDir();

    try {
        Config::set('filesystems.disks.anexos', ['driver' => 'local', 'root' => $root]);
        $manager = new StorageManager();
        $disk = $manager->disk('anexos');

        assertTrue($disk instanceof LocalDisk);
        assertSame('anexos', $disk->name(), 'o nome gravado na linha e o da config');
        assertTrue($disk === $manager->disk('anexos'));
    } finally {
        Config::reset('filesystems');
    }
});

it('disk() sem nome usa filesystems.default', function (): void {
    try {
        Config::set('filesystems.default', 'anexos');
        Config::set('filesystems.disks.anexos', ['driver' => 'local', 'root' => tempDir()]);

        assertSame('anexos', (new StorageManager())->disk()->name());
    } finally {
        Config::reset('filesystems');
    }
});

it('disco ou driver desconhecido da erro com o nome', function (): void {
    try {
        Config::set('filesystems.disks.ftp', ['driver' => 'ftp']);
        $manager = new StorageManager();

        try {
            $manager->disk('nao-existe');
            throw new RuntimeException('deveria ter lancado');
        } catch (InvalidArgumentException $exception) {
            assertContains('nao-existe', $exception->getMessage());
        }

        try {
            $manager->disk('ftp');
            throw new RuntimeException('deveria ter lancado');
        } catch (InvalidArgumentException $exception) {
            assertContains('ftp', $exception->getMessage());
        }
    } finally {
        Config::reset('filesystems');
    }
});

it('config padrao tem o disco local em storage/uploads', function (): void {
    $disk = (new StorageManager())->disk('local');

    assertTrue($disk instanceof LocalDisk);
    assertSame(dirname(__DIR__, 2) . '/storage/uploads/a.txt', $disk->absolutePath('a.txt'));
});

it('Storage::disk usa o manager do container e swap troca um disco nos testes', function (): void {
    $fake = new LocalDisk(tempDir(), 's3');

    try {
        Storage::swap('s3', $fake);
        assertTrue(Storage::disk('s3') === $fake);
        assertTrue(Storage::disk('local') instanceof LocalDisk);
    } finally {
        Storage::reset();
    }
});

it('UploadService grava no disco pedido pelo nome', function (): void {
    $root = tempDir();
    $source = tempDir() . '/foto.png';
    file_put_contents($source, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    try {
        Storage::swap('fotos', new LocalDisk($root, 'fotos'));
        $service = new App\Services\Storage\UploadService(null, tempDir(), static fn (string $from, string $to): bool => copy($from, $to));
        $result = $service->store(['tmp_name' => $source, 'name' => 'foto.png', 'error' => UPLOAD_ERR_OK], 'avatars', 1024 * 1024, App\Storage\MimeTypes::IMAGES, disk: 'fotos');

        assertTrue($result->isOk());
        assertSame('fotos', $result->data()['disk']);
        assertTrue(is_file($root . '/' . $result->data()['path']));
    } finally {
        Storage::reset();
    }
});

it('LocalDisk::files lista os caminhos relativos e pula ocultos e a passagem', function (): void {
    $root = tempDir();
    $disk = new LocalDisk($root);
    $file = tempDir() . '/x';
    file_put_contents($file, 'x');
    $disk->put('a/1.txt', $file);
    $disk->put('a/b/2.txt', $file);
    $disk->put('c.txt', $file);
    mkdir($root . '/.staging');
    file_put_contents($root . '/.staging/tmp', 'x');
    file_put_contents($root . '/.htaccess', 'x');
    $all = iterator_to_array($disk->files(), false);
    sort($all);

    assertSame(['a/1.txt', 'a/b/2.txt', 'c.txt'], $all);
    $some = iterator_to_array($disk->files('a/b'), false);
    assertSame(['a/b/2.txt'], $some);
    assertSame([], iterator_to_array($disk->files('nao'), false));
});
