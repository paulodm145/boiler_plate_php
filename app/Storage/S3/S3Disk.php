<?php

namespace App\Storage\S3;

use App\Http\Client\HttpResponse;
use App\Storage\Disk;
use App\Storage\StorageException;
use App\Storage\StoragePath;
use App\Storage\TemporaryUrls;
use DateTimeInterface;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Disco num bucket S3 (ou compativel), sem SDK. Bucket privado: o navegador
 * so recebe o arquivo pelo FileResponse (proxy) ou por link assinado de ate
 * 15 minutos (TemporaryUrls). Arquivo acima de multipart_threshold vai em
 * partes de multipart_part_size; se uma parte falha, o envio e abortado.
 */
final class S3Disk implements Disk, TemporaryUrls
{
    private const DEFAULT_THRESHOLD = 64 * 1024 * 1024;
    private const DEFAULT_PART_SIZE = 16 * 1024 * 1024;

    public function __construct(private readonly string $name, private readonly S3Client $client)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function put(string $path, string $localFile, array $options = []): void
    {
        StoragePath::assertSafe($path);

        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new StorageException('Arquivo local para enviar ao S3 nao pode ser lido.');
        }

        $headers = ['Content-Type' => (string) ($options['mime'] ?? 'application/octet-stream')] + $this->encryptionHeaders();
        $key = $this->client->key($path);

        if ((int) filesize($localFile) > (int) $this->client->option('multipart_threshold', self::DEFAULT_THRESHOLD)) {
            $this->putMultipart($key, $localFile, $headers);

            return;
        }

        $response = $this->client->request('PUT', $key, [], $headers, bodyFile: $localFile);
        $this->expectSuccess('PutObject', $response);
    }

    public function exists(string $path): bool
    {
        return $this->size($path) !== null;
    }

    public function size(string $path): ?int
    {
        StoragePath::assertSafe($path);
        $response = $this->client->request('HEAD', $this->client->key($path));

        if ($response->status === 404) {
            return null;
        }

        $this->expectSuccess('HeadObject', $response);

        return (int) $response->header('content-length');
    }

    public function delete(string $path): void
    {
        StoragePath::assertSafe($path);
        $response = $this->client->request('DELETE', $this->client->key($path));

        if ($response->status !== 404) {
            $this->expectSuccess('DeleteObject', $response);
        }
    }

    /** CopyObject + DeleteObject (o S3 nao tem rename). Limite do CopyObject: 5 GB. */
    public function move(string $from, string $to): bool
    {
        StoragePath::assertSafe($from);
        StoragePath::assertSafe($to);

        $response = $this->client->request(
            'PUT',
            $this->client->key($to),
            [],
            ['x-amz-copy-source' => $this->client->copySource($this->client->key($from))] + $this->encryptionHeaders()
        );

        if ($response->status === 404) {
            return false;
        }

        $this->expectSuccess('CopyObject', $response);
        $this->delete($from);

        return true;
    }

    public function deleteDirectory(string $prefix): void
    {
        StoragePath::assertSafe($prefix);
        $listPrefix = $this->client->key($prefix) . '/';
        $token = null;

        do {
            $query = ['list-type' => '2', 'prefix' => $listPrefix] + ($token !== null ? ['continuation-token' => $token] : []);
            $response = $this->client->request('GET', '', $query);
            $this->expectSuccess('ListObjectsV2', $response);
            $xml = $this->xml($response);
            $keys = [];

            foreach ($xml->Contents ?? [] as $object) {
                $keys[] = (string) $object->Key;
            }

            if ($keys !== []) {
                $this->deleteKeys($keys);
            }

            $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token !== null && $token !== '');
    }

    public function writeTo(string $path, $stream): bool
    {
        StoragePath::assertSafe($path);
        $response = $this->client->request('GET', $this->client->key($path), sink: $stream);

        if ($response->status === 404) {
            return false;
        }

        $this->expectSuccess('GetObject', $response);

        return true;
    }

    public function download(string $path): ?string
    {
        $local = tempnam(sys_get_temp_dir(), 's3');
        $stream = $local === false ? false : fopen($local, 'wb');

        if ($stream === false) {
            throw new StorageException('Nao foi possivel criar o arquivo temporario.');
        }

        try {
            $found = $this->writeTo($path, $stream);
        } catch (\Throwable $failure) {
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

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, string $mimeType, string $contentDisposition): string
    {
        StoragePath::assertSafe($path);
        $seconds = $expiresAt->getTimestamp() - $this->client->now()->getTimestamp();

        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException('Link assinado precisa valer entre 1 segundo e 15 minutos.');
        }

        return $this->client->presignedUrl($this->client->key($path), $seconds, [
            'response-content-type' => $mimeType,
            'response-content-disposition' => $contentDisposition,
        ]);
    }

    /** @param array<string, string> $headers */
    private function putMultipart(string $key, string $localFile, array $headers): void
    {
        $created = $this->client->request('POST', $key, ['uploads' => ''], $headers, retryable: true);
        $this->expectSuccess('CreateMultipartUpload', $created);
        $uploadId = (string) $this->xml($created)->UploadId;

        if ($uploadId === '') {
            throw new StorageException('S3 CreateMultipartUpload nao devolveu UploadId.');
        }

        $partSize = max(1, (int) $this->client->option('multipart_part_size', self::DEFAULT_PART_SIZE));
        $input = fopen($localFile, 'rb');
        $parts = [];

        try {
            for ($number = 1; !feof($input); $number++) {
                $chunk = (string) fread($input, $partSize);

                if ($chunk === '' && $number > 1) {
                    break;
                }

                $response = $this->client->request('PUT', $key, ['partNumber' => (string) $number, 'uploadId' => $uploadId], [], $chunk);
                $this->expectSuccess('UploadPart', $response);
                $parts[$number] = (string) $response->header('etag');
            }

            $xml = '<CompleteMultipartUpload>';

            foreach ($parts as $number => $etag) {
                $xml .= '<Part><PartNumber>' . $number . '</PartNumber><ETag>' . htmlspecialchars($etag, ENT_XML1) . '</ETag></Part>';
            }

            $xml .= '</CompleteMultipartUpload>';
            $completed = $this->client->request('POST', $key, ['uploadId' => $uploadId], ['Content-Type' => 'application/xml'], $xml, retryable: true);
            $this->expectSuccess('CompleteMultipartUpload', $completed);
        } catch (\Throwable $failure) {
            $this->client->request('DELETE', $key, ['uploadId' => $uploadId]);
            throw $failure;
        } finally {
            fclose($input);
        }
    }

    /** @param list<string> $keys ate 1000 (uma pagina do ListObjectsV2) */
    private function deleteKeys(array $keys): void
    {
        $xml = '<Delete><Quiet>true</Quiet>';

        foreach ($keys as $key) {
            $xml .= '<Object><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key></Object>';
        }

        $xml .= '</Delete>';
        $response = $this->client->request('POST', '', ['delete' => ''], [
            'Content-Type' => 'application/xml',
            'Content-MD5' => base64_encode(md5($xml, true)),
        ], $xml, retryable: true);

        $this->expectSuccess('DeleteObjects', $response);
    }

    /** @return array<string, string> */
    private function encryptionHeaders(): array
    {
        $sse = (string) $this->client->option('sse', '');

        return $sse === '' ? [] : ['x-amz-server-side-encryption' => $sse];
    }

    /** O S3 pode responder 200 com <Error> no corpo (CopyObject, Complete, DeleteObjects). */
    private function expectSuccess(string $operation, HttpResponse $response): void
    {
        if ($response->successful() && !str_contains($response->body, '<Error>')) {
            return;
        }

        $code = preg_match('#<Code>([A-Za-z0-9.]{1,64})</Code>#', $response->body, $match) ? ' (' . $match[1] . ')' : '';

        throw new StorageException('S3 ' . $operation . ' falhou: HTTP ' . $response->status . $code . ' no disco "' . $this->name . '".');
    }

    private function xml(HttpResponse $response): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new StorageException('S3 devolveu XML invalido no disco "' . $this->name . '".');
        }

        return $xml;
    }
}
