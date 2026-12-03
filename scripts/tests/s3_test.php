<?php

declare(strict_types=1);

use App\Core\Config;
use App\Http\Client\FakeTransport;
use App\Http\Client\HttpClient;
use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;
use App\Http\FileResponse;
use App\Storage\S3\S3Client;
use App\Storage\S3\S3Disk;
use App\Storage\S3\S3Signer;
use App\Storage\StorageException;
use App\Storage\StorageManager;
use App\Storage\StoredFile;
use App\Storage\TemporaryUrls;

echo "\nS3\n";

const AWS_EXAMPLE_KEY = 'AKIAIOSFODNN7EXAMPLE';
const AWS_EXAMPLE_SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

function awsExampleTime(): DateTimeImmutable
{
    return new DateTimeImmutable('2013-05-24 00:00:00', new DateTimeZone('UTC'));
}

/** @return array<string, mixed> */
function s3TestConfig(array $overrides = []): array
{
    return $overrides + [
        'driver' => 's3',
        'key' => 'chave-teste',
        'secret' => 'segredo-teste',
        'region' => 'us-east-1',
        'bucket' => 'bucket-teste',
        'endpoint' => 'https://s3.exemplo.test',
        'use_path_style_endpoint' => true,
        'root' => '',
        'multipart_threshold' => 64 * 1024 * 1024,
        'multipart_part_size' => 16 * 1024 * 1024,
        'sse' => '',
    ];
}

function s3FakeDisk(FakeTransport $transport, array $config = []): S3Disk
{
    $http = new HttpClient($transport, 1, 1, static fn () => null);

    return new S3Disk('s3', new S3Client(s3TestConfig($config), $http, static fn () => awsExampleTime()));
}

it('SigV4: exemplo GET Object da documentacao da AWS', function (): void {
    $signer = new S3Signer(AWS_EXAMPLE_KEY, AWS_EXAMPLE_SECRET, 'us-east-1');
    $headers = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', ['Range' => 'bytes=0-9'], S3Signer::EMPTY_PAYLOAD, awsExampleTime());

    assertSame(
        'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
        $headers['Authorization']
    );
    assertSame('20130524T000000Z', $headers['x-amz-date']);
});

it('SigV4: exemplo de URL pre-assinada da documentacao da AWS', function (): void {
    $signer = new S3Signer(AWS_EXAMPLE_KEY, AWS_EXAMPLE_SECRET, 'us-east-1');
    $url = $signer->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', 86400, awsExampleTime());

    assertContains('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);
    assertContains('X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request', $url);
});

it('chave com acento, espaco e barra: cada segmento codificado uma vez', function (): void {
    $fake = new FakeTransport([new HttpResponse(200, ['content-length' => '3'])]);
    s3FakeDisk($fake, ['root' => 'app'])->size('pasta/relatório final+1.pdf');

    assertSame('https://s3.exemplo.test/bucket-teste/app/pasta/relat%C3%B3rio%20final%2B1.pdf', $fake->requests[0]->url);
    assertSame('HEAD', $fake->requests[0]->method);
});

it('estilo virtual: bucket no host', function (): void {
    $fake = new FakeTransport([new HttpResponse(404)]);
    s3FakeDisk($fake, ['use_path_style_endpoint' => false, 'endpoint' => ''])->exists('a.txt');

    assertSame('https://bucket-teste.s3.us-east-1.amazonaws.com/a.txt', $fake->requests[0]->url);
});

it('put pequeno: PUT com Content-Type, hash do corpo e SSE', function (): void {
    $file = tempnam(sys_get_temp_dir(), 's3');
    file_put_contents($file, 'abc');
    $fake = new FakeTransport([new HttpResponse(200)]);
    s3FakeDisk($fake, ['sse' => 'AES256'])->put('a.pdf', $file, ['mime' => 'application/pdf']);
    $request = $fake->requests[0];

    assertSame('PUT', $request->method);
    assertSame($file, $request->bodyFile);
    assertSame('application/pdf', $request->headers['Content-Type']);
    assertSame(hash('sha256', 'abc'), $request->headers['x-amz-content-sha256']);
    assertSame('AES256', $request->headers['x-amz-server-side-encryption']);
    assertContains('SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date;x-amz-server-side-encryption', $request->headers['Authorization']);
});

it('put grande: multipart em partes e Complete com os ETags na ordem', function (): void {
    $file = tempnam(sys_get_temp_dir(), 's3');
    file_put_contents($file, str_repeat('a', 10) . str_repeat('b', 10) . 'c');
    $fake = new FakeTransport(static function (HttpRequest $request): HttpResponse {
        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        if ($request->method === 'POST' && array_key_exists('uploads', $query)) {
            return new HttpResponse(200, [], '<InitiateMultipartUploadResult><UploadId>up-1</UploadId></InitiateMultipartUploadResult>');
        }

        if ($request->method === 'PUT') {
            return new HttpResponse(200, ['etag' => '"etag-' . $query['partNumber'] . '"']);
        }

        return new HttpResponse(200, [], '<CompleteMultipartUploadResult/>');
    });
    s3FakeDisk($fake, ['multipart_threshold' => 15, 'multipart_part_size' => 10])->put('g.bin', $file);

    assertSame(5, count($fake->requests));
    assertSame(['POST', 'PUT', 'PUT', 'PUT', 'POST'], array_map(fn ($r) => $r->method, $fake->requests));
    assertSame(str_repeat('b', 10), $fake->requests[2]->body);
    assertSame('c', $fake->requests[3]->body);
    assertContains('<Part><PartNumber>3</PartNumber><ETag>"etag-3"</ETag></Part>', $fake->requests[4]->body);
    assertContains('uploadId=up-1', $fake->requests[4]->url);
});

it('multipart com parte falhando aborta o envio e lanca', function (): void {
    $file = tempnam(sys_get_temp_dir(), 's3');
    file_put_contents($file, str_repeat('a', 25));
    $fake = new FakeTransport([
        new HttpResponse(200, [], '<InitiateMultipartUploadResult><UploadId>up-2</UploadId></InitiateMultipartUploadResult>'),
        new HttpResponse(200, ['etag' => '"1"']),
        new HttpResponse(403, [], '<Error><Code>AccessDenied</Code></Error>'),
        new HttpResponse(204),
    ]);

    assertThrowsClass(StorageException::class, fn () => s3FakeDisk($fake, ['multipart_threshold' => 15, 'multipart_part_size' => 10])->put('g.bin', $file));
    assertSame('DELETE', $fake->requests[3]->method);
    assertContains('uploadId=up-2', $fake->requests[3]->url);
});

it('erro inesperado vira StorageException com o codigo da AWS e sem segredo', function (): void {
    $fake = new FakeTransport([new HttpResponse(403, [], '<Error><Code>SignatureDoesNotMatch</Code><Message>x</Message></Error>')]);

    try {
        s3FakeDisk($fake)->exists('a.txt');
        throw new RuntimeException('deveria ter lancado');
    } catch (StorageException $exception) {
        assertContains('SignatureDoesNotMatch', $exception->getMessage());
        assertFalse(str_contains($exception->getMessage(), 'segredo-teste'));
    }
});

it('CopyObject com 200 e <Error> no corpo nao conta como movido', function (): void {
    $fake = new FakeTransport([new HttpResponse(200, [], '<Error><Code>InternalError</Code></Error>')]);

    assertThrowsClass(StorageException::class, fn () => s3FakeDisk($fake)->move('a.txt', 'b.txt'));
    assertSame(1, count($fake->requests), 'a origem nao e apagada');
});

it('temporaryUrl forca tipo e disposition e recusa mais de 15 minutos', function (): void {
    $disk = s3FakeDisk(new FakeTransport());
    $url = $disk->temporaryUrl('a.pdf', awsExampleTime()->modify('+300 seconds'), 'application/pdf', 'attachment; filename="a.pdf"');

    assertTrue($disk instanceof TemporaryUrls);
    assertContains('X-Amz-Expires=300', $url);
    assertContains('response-content-type=application%2Fpdf', $url);
    assertContains('response-content-disposition=attachment%3B%20filename%3D%22a.pdf%22', $url);
    assertThrowsClass(InvalidArgumentException::class, fn () => $disk->temporaryUrl('a.pdf', awsExampleTime()->modify('+901 seconds'), 'application/pdf', 'attachment'));
    assertThrowsClass(InvalidArgumentException::class, fn () => $disk->temporaryUrl('a.pdf', awsExampleTime(), 'application/pdf', 'attachment'));
});

it('StorageManager monta o disco s3 e recusa config incompleta sem mostrar valores', function (): void {
    try {
        Config::set('filesystems.disks.arquivos', s3TestConfig());
        assertTrue((new StorageManager())->disk('arquivos') instanceof S3Disk);
        assertSame('arquivos', (new StorageManager())->disk('arquivos')->name());

        Config::set('filesystems.disks.incompleto', s3TestConfig(['secret' => '', 'bucket' => '']));

        try {
            (new StorageManager())->disk('incompleto');
            throw new RuntimeException('deveria ter lancado');
        } catch (InvalidArgumentException $exception) {
            assertContains('secret', $exception->getMessage());
            assertFalse(str_contains($exception->getMessage(), 'chave-teste'));
        }
    } finally {
        Config::reset('filesystems');
    }
});

it('FileResponse com redirect manda 302 para o link assinado; sem, faz proxy', function (): void {
    $disk = s3FakeDisk(new FakeTransport());
    $file = new StoredFile($disk, 'a.pdf', 'application/pdf', 'a.pdf', inline: true);
    $location = FileResponse::redirectLocation($file, awsExampleTime());

    assertContains('response-content-disposition=inline', (string) $location);
    assertSame(null, FileResponse::redirectLocation(new StoredFile(new App\Storage\LocalDisk(tempDir()), 'a.pdf', 'application/pdf', 'a.pdf'), awsExampleTime()));

    $svg = FileResponse::redirectLocation(new StoredFile($disk, 'a.svg', 'image/svg+xml', 'a.svg', inline: true), awsExampleTime());
    assertContains('response-content-disposition=attachment', (string) $svg, 'SVG sempre baixa, inclusive pelo link');
});

if (s3TestEndpoint() !== null) {
    diskContract('S3Disk (' . s3TestEndpoint() . ')', static function (): S3Disk {
        $config = s3TestConfig([
            'endpoint' => s3TestEndpoint(),
            'key' => getenv('TEST_S3_KEY') ?: 'teste',
            'secret' => getenv('TEST_S3_SECRET') ?: 'teste-segredo',
            'bucket' => 'teste-' . bin2hex(random_bytes(4)),
            'root' => 'app',
        ]);
        $client = new S3Client($config, new HttpClient());
        $created = $client->request('PUT', '');

        if (!$created->successful()) {
            throw new RuntimeException('Nao criou o bucket de teste: HTTP ' . $created->status);
        }

        return new S3Disk('s3', $client);
    });

    it('S3Disk (servidor local): multipart de verdade', function (): void {
        $config = s3TestConfig([
            'endpoint' => s3TestEndpoint(),
            'key' => getenv('TEST_S3_KEY') ?: 'teste',
            'secret' => getenv('TEST_S3_SECRET') ?: 'teste-segredo',
            'bucket' => 'teste-' . bin2hex(random_bytes(4)),
            'multipart_threshold' => 6 * 1024 * 1024,
            'multipart_part_size' => 5 * 1024 * 1024,
        ]);
        $client = new S3Client($config, new HttpClient());
        $client->request('PUT', '');
        $disk = new S3Disk('s3', $client);
        $file = tempnam(sys_get_temp_dir(), 's3');
        file_put_contents($file, random_bytes(11 * 1024 * 1024 + 7));

        $disk->put('grande.bin', $file);
        $local = $disk->download('grande.bin');

        assertSame(filesize($file), $disk->size('grande.bin'));
        assertSame(hash_file('sha256', $file), hash_file('sha256', (string) $local));
        @unlink((string) $local);
    });

    it('S3Disk (servidor local): link assinado baixa o arquivo', function (): void {
        $config = s3TestConfig([
            'endpoint' => s3TestEndpoint(),
            'key' => getenv('TEST_S3_KEY') ?: 'teste',
            'secret' => getenv('TEST_S3_SECRET') ?: 'teste-segredo',
            'bucket' => 'teste-' . bin2hex(random_bytes(4)),
        ]);
        $client = new S3Client($config, new HttpClient());
        $client->request('PUT', '');
        $disk = new S3Disk('s3', $client);
        $file = tempnam(sys_get_temp_dir(), 's3');
        file_put_contents($file, 'conteudo do link');
        $disk->put('pasta/a.txt', $file);

        $url = $disk->temporaryUrl('pasta/a.txt', new DateTimeImmutable('+60 seconds'), 'text/plain', 'attachment; filename="a.txt"');
        $response = (new HttpClient())->send(new HttpRequest('GET', $url));

        assertSame(200, $response->status);
        assertSame('conteudo do link', $response->body);
        assertContains('attachment', (string) $response->header('content-disposition'));
    });
} else {
    echo "  (S3 de verdade pulado: defina TEST_S3_ENDPOINT, ex.: http://minio:9000)\n";
}
