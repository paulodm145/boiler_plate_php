<?php

declare(strict_types=1);

use App\Core\Doctor;
use App\Queue\Job;
use App\Queue\MySqlQueueDriver;
use App\Queue\PostgresQueueDriver;
use App\Queue\Queue;
use App\Services\Storage\UploadService;
use App\Storage\LocalDisk;
use App\Storage\MimeTypes;
use App\Storage\Storage;
use App\Storage\StorageException;
use App\Storage\TransferFileJob;

echo "\nStorage (envio pela fila)\n";

const TRANSFER_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAAJJRU5ErkJggg==';

final class TransferFollowUpJob extends Job
{
    public function handle(): void
    {
    }
}

/** Upload de teste: PNG de 1 pixel, "movido" por copy (nao veio de upload HTTP). */
function transferUploadFixture(): array
{
    $source = tempDir() . '/foto.png';
    file_put_contents($source, base64_decode(TRANSFER_PNG));

    return ['tmp_name' => $source, 'name' => 'foto.png', 'error' => UPLOAD_ERR_OK];
}

/** Discos "local" (passagem) e "nuvem" (destino) em pastas temporarias. @return array{0: LocalDisk, 1: LocalDisk} */
function transferDisks(): array
{
    $local = new LocalDisk(tempDir(), 'local');
    $cloud = new LocalDisk(tempDir(), 'nuvem');
    Storage::swap('local', $local);
    Storage::swap('nuvem', $cloud);

    return [$local, $cloud];
}

it('async: grava no disco de passagem, a linha nasce com o disco de destino e o job vai para a fila "files"', function (): void {
    [$local, $cloud] = transferDisks();
    $pushed = [];

    try {
        $service = new UploadService(null, tempDir(), static fn (string $from, string $to): bool => copy($from, $to), static function (Job $job, string $queue) use (&$pushed): void {
            $pushed[] = [$job, $queue];
        });
        $result = $service->store(transferUploadFixture(), 'fotos', 1024 * 1024, MimeTypes::IMAGES, disk: 'nuvem', async: true, then: ['job' => TransferFollowUpJob::class, 'data' => ['photo_uuid' => 'u-1']]);
        $data = $result->data();

        assertTrue($result->isOk());
        assertSame('nuvem', $data['disk']);
        assertTrue($data['pending']);
        assertTrue($local->exists($data['path']), 'fica no disco de passagem ate o worker copiar');
        assertFalse($cloud->exists($data['path']));
        assertSame(1, count($pushed));
        assertTrue($pushed[0][0] instanceof TransferFileJob);
        assertSame('files', $pushed[0][1]);
        assertSame([
            'from' => 'local',
            'to' => 'nuvem',
            'path' => $data['path'],
            'mime' => 'image/png',
            'then' => ['job' => TransferFollowUpJob::class, 'data' => ['photo_uuid' => 'u-1']],
        ], $pushed[0][0]->data());
    } finally {
        Storage::reset();
    }
});

it('async para o proprio disco de passagem e sincrono', function (): void {
    [$local] = transferDisks();
    $pushed = 0;

    try {
        $service = new UploadService(null, tempDir(), static fn (string $from, string $to): bool => copy($from, $to), static function () use (&$pushed): void {
            $pushed++;
        });
        $data = $service->store(transferUploadFixture(), 'fotos', 1024 * 1024, MimeTypes::IMAGES, disk: 'local', async: true)->data();

        assertFalse($data['pending']);
        assertTrue($local->exists($data['path']));
        assertSame(0, $pushed);
    } finally {
        Storage::reset();
    }
});

it('then com classe que nao e Job e recusado antes de gravar', function (): void {
    transferDisks();

    try {
        $service = new UploadService(null, tempDir(), static fn (string $from, string $to): bool => copy($from, $to), static fn () => null);
        assertThrowsClass(InvalidArgumentException::class, fn () => $service->store(transferUploadFixture(), 'fotos', 1024 * 1024, MimeTypes::IMAGES, disk: 'nuvem', async: true, then: ['job' => stdClass::class]));
    } finally {
        Storage::reset();
    }
});

it('TransferFileJob copia para o destino e apaga a passagem; rodar de novo nao quebra', function (): void {
    [$local, $cloud] = transferDisks();
    $file = tempDir() . '/x.txt';
    file_put_contents($file, 'conteudo');
    $local->put('docs/x.txt', $file);

    try {
        $job = new TransferFileJob(['from' => 'local', 'to' => 'nuvem', 'path' => 'docs/x.txt', 'mime' => 'text/plain']);
        $job->handle();

        assertFalse($local->exists('docs/x.txt'));
        assertSame(8, $cloud->size('docs/x.txt'));

        $job->handle();
        assertSame(8, $cloud->size('docs/x.txt'));
    } finally {
        Storage::reset();
    }
});

it('TransferFileJob sem origem e sem destino lanca (vai para nova tentativa e depois failed_jobs)', function (): void {
    transferDisks();

    try {
        assertThrowsClass(StorageException::class, fn () => (new TransferFileJob(['from' => 'local', 'to' => 'nuvem', 'path' => 'nao/existe.txt']))->handle());
        assertThrowsClass(InvalidArgumentException::class, fn () => (new TransferFileJob(['from' => 'local', 'to' => 'nuvem', 'path' => '../fora']))->handle());
    } finally {
        Storage::reset();
    }
});

it('TransferFileJob enfileira o job de "then" depois de copiar', function (): void {
    [$local] = transferDisks();
    $db = testDatabase();
    runMigrationFixture($db, '007_create_jobs_table.sql');
    runMigrationFixture($db, '008_create_failed_jobs_table.sql');
    Queue::swap($db->driver() === 'pgsql' ? new PostgresQueueDriver($db) : new MySqlQueueDriver($db), new App\Queue\FailedJobRepository($db));
    $file = tempDir() . '/x.txt';
    file_put_contents($file, 'x');
    $local->put('a.txt', $file);

    try {
        (new TransferFileJob(['from' => 'local', 'to' => 'nuvem', 'path' => 'a.txt', 'then' => ['job' => TransferFollowUpJob::class, 'data' => ['k' => 'v'], 'queue' => 'default']]))->handle();
        $payload = json_decode((string) $db->fetch('SELECT payload FROM jobs')['payload'], true);

        assertSame(TransferFollowUpJob::class, $payload['job']);
        assertSame(['k' => 'v'], $payload['data']);
    } finally {
        Queue::reset();
        Storage::reset();
    }
});

it('doctor: disco padrao inexistente falha; disco remoto configurado exige curl', function (): void {
    $disks = [
        'local' => ['driver' => 'local'],
        's3' => ['driver' => 's3', 'bucket' => 'meu-bucket'],
        'google' => ['driver' => 'google', 'folder_id' => ''],
    ];

    assertTrue(Doctor::filesystems('local', $disks, ['curl', 'openssl', 'SimpleXML'])['ok']);
    assertContains('s3', Doctor::filesystems('local', $disks, ['curl', 'openssl', 'SimpleXML'])['detail']);
    assertFalse(str_contains(Doctor::filesystems('local', $disks, ['curl', 'openssl', 'SimpleXML'])['detail'], 'google'), 'google sem pasta nao esta configurado');
    assertFalse(Doctor::filesystems('ftp', $disks, ['curl', 'openssl', 'SimpleXML'])['ok']);
    assertFalse(Doctor::filesystems('local', $disks, ['openssl', 'SimpleXML'])['ok']);
    assertContains('curl', Doctor::filesystems('local', $disks, ['openssl', 'SimpleXML'])['detail']);
});
