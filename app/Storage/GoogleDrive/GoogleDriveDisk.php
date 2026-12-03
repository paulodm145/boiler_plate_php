<?php

namespace App\Storage\GoogleDrive;

use App\Http\Client\HttpClient;
use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;
use App\Storage\Disk;
use App\Storage\DownloadsToTempFile;
use App\Storage\StorageException;
use App\Storage\StoragePath;

/**
 * Disco numa pasta do Google Drive (folder_id), sem SDK.
 *
 * O Drive nao tem caminhos: cada segmento do caminho vira uma pasta e o arquivo
 * leva o ultimo segmento como nome. Para achar um caminho sem buscar por nome
 * (nomes se repetem no Drive), arquivo e pasta guardam em appProperties.p o
 * sha256 de folder_id + caminho; uma consulta acha qualquer profundidade.
 *
 * Ate resumable_threshold o envio e multipart (uma requisicao); acima, upload
 * resumable em pedacos de chunk_size (multiplo de 256 KB). delete e definitivo,
 * ou vai para a lixeira com trash = true. Drive compartilhado: shared_drive_id.
 */
final class GoogleDriveDisk implements Disk
{
    use DownloadsToTempFile;

    private const API = 'https://www.googleapis.com/drive/v3/files';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const FOLDER = 'application/vnd.google-apps.folder';

    /** @var array<string, string> caminho da pasta => id (so neste processo) */
    private array $folders = [];
    private readonly GoogleAccessToken $token;

    /** @param array<string, mixed> $config de config('filesystems.disks.<nome>') */
    public function __construct(
        private readonly string $name,
        private readonly array $config,
        private readonly HttpClient $http = new HttpClient(),
        ?GoogleAccessToken $token = null
    ) {
        $this->token = $token ?? new GoogleAccessToken($config, $http);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function put(string $path, string $localFile, array $options = []): void
    {
        StoragePath::assertSafe($path);

        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new StorageException('Arquivo local para enviar ao Google Drive nao pode ser lido.');
        }

        $mime = (string) ($options['mime'] ?? 'application/octet-stream');
        $existing = $this->find($path, false);
        [$folder, $name] = $this->split($path);

        $metadata = $existing !== null
            ? ['mimeType' => $mime]
            : ['name' => $name, 'mimeType' => $mime, 'parents' => [$this->ensureFolder($folder)], 'appProperties' => ['p' => $this->hash($path)]];
        $size = (int) filesize($localFile);

        if ($size > (int) ($this->config['resumable_threshold'] ?? 5 * 1024 * 1024)) {
            $this->putResumable($existing['id'] ?? null, $metadata, $localFile, $mime, $size);

            return;
        }

        $boundary = 'disk' . bin2hex(random_bytes(12));
        $body = '--' . $boundary . "\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\r\n"
            . '--' . $boundary . "\r\nContent-Type: " . $mime . "\r\n\r\n" . file_get_contents($localFile) . "\r\n"
            . '--' . $boundary . '--';

        $response = $existing === null
            ? $this->request('POST', self::UPLOAD, ['uploadType' => 'multipart', 'fields' => 'id'], ['Content-Type' => 'multipart/related; boundary=' . $boundary], $body)
            : $this->request('PATCH', self::UPLOAD . '/' . rawurlencode($existing['id']), ['uploadType' => 'multipart', 'fields' => 'id'], ['Content-Type' => 'multipart/related; boundary=' . $boundary], $body);

        $this->expectSuccess('upload', $response);
    }

    public function exists(string $path): bool
    {
        return $this->size($path) !== null;
    }

    public function size(string $path): ?int
    {
        StoragePath::assertSafe($path);
        $file = $this->find($path, false);

        return $file === null ? null : (int) ($file['size'] ?? 0);
    }

    public function delete(string $path): void
    {
        StoragePath::assertSafe($path);

        foreach ($this->findAll($path, false) as $file) {
            $this->remove($file['id']);
        }
    }

    public function move(string $from, string $to): bool
    {
        StoragePath::assertSafe($from);
        StoragePath::assertSafe($to);
        $source = $this->find($from, false);

        if ($source === null) {
            return false;
        }

        if ($from === $to) {
            return true;
        }

        $this->delete($to);
        [$folder, $name] = $this->split($to);
        $parent = $this->ensureFolder($folder);
        $current = array_values($source['parents'] ?? []);
        $query = in_array($parent, $current, true) ? [] : ['addParents' => $parent, 'removeParents' => implode(',', $current)];

        $response = $this->request('PATCH', self::API . '/' . rawurlencode($source['id']), $query + ['fields' => 'id'], ['Content-Type' => 'application/json; charset=UTF-8'], (string) json_encode([
            'name' => $name,
            'appProperties' => ['p' => $this->hash($to)],
        ], JSON_UNESCAPED_UNICODE));
        $this->expectSuccess('move', $response);

        return true;
    }

    /** Apagar a pasta leva junto o que esta dentro (definitivo ou para a lixeira). */
    public function deleteDirectory(string $prefix): void
    {
        StoragePath::assertSafe($prefix);

        foreach ($this->findAll($prefix, true) as $folder) {
            $this->remove($folder['id']);
        }

        foreach (array_keys($this->folders) as $path) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                unset($this->folders[$path]);
            }
        }
    }

    public function writeTo(string $path, $stream): bool
    {
        StoragePath::assertSafe($path);
        $file = $this->find($path, false);

        if ($file === null) {
            return false;
        }

        $response = $this->request('GET', self::API . '/' . rawurlencode($file['id']), ['alt' => 'media'], [], sink: $stream);

        if ($response->status === 404) {
            return false;
        }

        $this->expectSuccess('download', $response);

        return true;
    }

    /** @param array<string, mixed> $metadata */
    private function putResumable(?string $fileId, array $metadata, string $localFile, string $mime, int $size): void
    {
        $url = $fileId === null ? self::UPLOAD : self::UPLOAD . '/' . rawurlencode($fileId);
        $started = $this->request($fileId === null ? 'POST' : 'PATCH', $url, ['uploadType' => 'resumable', 'fields' => 'id'], [
            'Content-Type' => 'application/json; charset=UTF-8',
            'X-Upload-Content-Type' => $mime,
            'X-Upload-Content-Length' => (string) $size,
        ], (string) json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->expectSuccess('upload resumable', $started);
        $session = (string) $started->header('location');

        if (!str_starts_with($session, 'https://')) {
            throw new StorageException('Google Drive nao devolveu a sessao do upload resumable.');
        }

        $chunkSize = max(1, (int) ($this->config['chunk_size'] ?? 8 * 1024 * 1024));
        $input = fopen($localFile, 'rb');

        try {
            for ($offset = 0; $offset < $size; $offset += strlen($chunk)) {
                $chunk = (string) fread($input, $chunkSize);

                if ($chunk === '') {
                    throw new StorageException('Arquivo local mudou durante o envio ao Google Drive.');
                }

                $end = $offset + strlen($chunk) - 1;
                $response = $this->http->send(new HttpRequest('PUT', $session, [
                    'Authorization' => 'Bearer ' . $this->token->get(),
                    'Content-Type' => $mime,
                    'Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $size,
                ], $chunk));

                $last = $end + 1 >= $size;

                if (!$last && $response->status !== 308 || $last && !$response->successful()) {
                    $this->expectSuccess('upload resumable', $response->status === 308 ? new HttpResponse(500) : $response);
                }
            }
        } finally {
            fclose($input);
        }
    }

    /** Id da pasta do caminho ("" = folder_id), criando o que faltar. */
    private function ensureFolder(string $path): string
    {
        if ($path === '') {
            return (string) $this->config['folder_id'];
        }

        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }

        $found = $this->find($path, true);

        if ($found !== null) {
            return $this->folders[$path] = $found['id'];
        }

        [$parentPath, $name] = $this->split($path);
        $parent = $this->ensureFolder($parentPath);
        $response = $this->request('POST', self::API, ['fields' => 'id'], ['Content-Type' => 'application/json; charset=UTF-8'], (string) json_encode([
            'name' => $name,
            'mimeType' => self::FOLDER,
            'parents' => [$parent],
            'appProperties' => ['p' => $this->hash($path)],
        ], JSON_UNESCAPED_UNICODE));
        $this->expectSuccess('criar pasta', $response);

        return $this->folders[$path] = (string) ($response->json()['id'] ?? '');
    }

    /** @return array<string, mixed>|null */
    private function find(string $path, bool $folder): ?array
    {
        return $this->findAll($path, $folder)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function findAll(string $path, bool $folder): array
    {
        $query = [
            'q' => "appProperties has { key='p' and value='" . $this->hash($path) . "' } and trashed = false and mimeType " . ($folder ? '=' : '!=') . " '" . self::FOLDER . "'",
            'fields' => 'files(id,size,parents)',
            'pageSize' => '100',
            'includeItemsFromAllDrives' => 'true',
        ];

        $sharedDrive = (string) ($this->config['shared_drive_id'] ?? '');

        if ($sharedDrive !== '') {
            $query += ['corpora' => 'drive', 'driveId' => $sharedDrive];
        }

        $response = $this->request('GET', self::API, $query);
        $this->expectSuccess('consulta', $response);
        $files = $response->json()['files'] ?? [];

        return is_array($files) ? array_values(array_filter($files, 'is_array')) : [];
    }

    private function remove(string $id): void
    {
        $url = self::API . '/' . rawurlencode($id);
        $response = !empty($this->config['trash'])
            ? $this->request('PATCH', $url, ['fields' => 'id'], ['Content-Type' => 'application/json; charset=UTF-8'], '{"trashed":true}')
            : $this->request('DELETE', $url);

        if ($response->status !== 404) {
            $this->expectSuccess('apagar', $response);
        }
    }

    /**
     * Requisicao autenticada; um 401 descarta o token e tenta uma vez com outro.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param resource|null $sink
     */
    private function request(string $method, string $url, array $query = [], array $headers = [], ?string $body = null, mixed $sink = null): HttpResponse
    {
        $query['supportsAllDrives'] = 'true';
        $full = $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        for ($attempt = 1; ; $attempt++) {
            $response = $this->http->send(new HttpRequest($method, $full, ['Authorization' => 'Bearer ' . $this->token->get()] + $headers, $body, sink: $sink));

            if ($response->status !== 401 || $attempt === 2 || ($sink !== null && $response->sinkBytes > 0)) {
                return $response;
            }

            $this->token->forget();
        }
    }

    private function expectSuccess(string $operation, HttpResponse $response): void
    {
        if ($response->successful()) {
            return;
        }

        $error = $response->json()['error'] ?? [];
        $reason = is_array($error) ? (string) ($error['errors'][0]['reason'] ?? $error['status'] ?? '') : '';
        $reason = (string) preg_replace('/[^A-Za-z_]/', '', $reason);

        throw new StorageException('Google Drive ' . $operation . ' falhou: HTTP ' . $response->status . ($reason !== '' ? ' (' . $reason . ')' : '') . ' no disco "' . $this->name . '".');
    }

    private function hash(string $path): string
    {
        return hash('sha256', (string) $this->config['folder_id'] . "\0" . $path);
    }

    /** @return array{0: string, 1: string} [pasta, ultimo segmento] */
    private function split(string $path): array
    {
        $position = strrpos($path, '/');

        return $position === false ? ['', $path] : [substr($path, 0, $position), substr($path, $position + 1)];
    }
}
