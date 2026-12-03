<?php

declare(strict_types=1);

use App\Http\Client\HttpRequest;
use App\Http\Client\HttpResponse;

/**
 * Google Drive em memoria, so com o que o GoogleDriveDisk usa: token, lista por
 * appProperties, criacao (metadados, multipart e resumable), PATCH de metadados
 * e de conteudo, alt=media, DELETE (pasta apaga os descendentes) e lixeira.
 * Serve de handler do FakeTransport. Nao prova o comportamento da API real.
 */
final class FakeDriveApi
{
    public const FOLDER = 'application/vnd.google-apps.folder';

    /** @var array<string, array{id: string, name: string, mimeType: string, parents: list<string>, appProperties: array<string, string>, content: string, trashed: bool}> */
    public array $files = [];
    /** @var array<string, array{meta: array, fileId: ?string, content: string, total: int}> */
    private array $sessions = [];
    public int $tokenRequests = 0;
    /** @var list<string> */
    public array $log = [];
    private int $next = 1;

    public function __construct(public readonly string $rootId = 'root-folder')
    {
        $this->files[$rootId] = ['id' => $rootId, 'name' => 'raiz', 'mimeType' => self::FOLDER, 'parents' => [], 'appProperties' => [], 'content' => '', 'trashed' => false];
    }

    public function __invoke(HttpRequest $request): HttpResponse
    {
        $parts = parse_url($request->url);
        $path = (string) $parts['path'];
        $query = [];

        foreach (explode('&', (string) ($parts['query'] ?? '')) as $pair) {
            if ($pair !== '') {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $query[rawurldecode($k)] = rawurldecode($v);
            }
        }

        $this->log[] = $request->method . ' ' . $path . (isset($query['uploadType']) ? ' ' . $query['uploadType'] : '');

        if (($request->headers['Authorization'] ?? '') !== 'Bearer token-falso' && $path !== '/token') {
            return $this->error(401, 'authError');
        }

        return match (true) {
            $path === '/token' => $this->token(),
            $path === '/drive/v3/files' && $request->method === 'GET' => $this->list($query),
            $path === '/drive/v3/files' && $request->method === 'POST' => $this->create(json_decode((string) $request->body, true), ''),
            $path === '/upload/drive/v3/files' || str_starts_with($path, '/upload/drive/v3/files/') => $this->upload($request, $path, $query),
            str_starts_with($path, '/upload-session/') => $this->chunk($request, substr($path, 16)),
            str_starts_with($path, '/drive/v3/files/') => $this->file($request, substr($path, 16), $query),
            default => $this->error(404, 'notFound'),
        };
    }

    public function liveCount(): int
    {
        return count(array_filter($this->files, fn (array $f): bool => !$f['trashed'])) - 1;
    }

    private function token(): HttpResponse
    {
        $this->tokenRequests++;

        return $this->json(200, ['access_token' => 'token-falso', 'expires_in' => 3599, 'token_type' => 'Bearer']);
    }

    private function list(array $query): HttpResponse
    {
        if (!preg_match("/appProperties has \\{ key='p' and value='([0-9a-f]{64})' \\} and trashed = false( and mimeType (=|!=) '([^']+)')?$/", $query['q'] ?? '', $m)) {
            return $this->error(400, 'invalidQuery');
        }

        $found = [];

        foreach ($this->files as $file) {
            $isFolder = $file['mimeType'] === self::FOLDER;
            $typeOk = !isset($m[3]) || $m[3] === '' || ($m[3] === '=' ? $isFolder : !$isFolder);

            if (!$file['trashed'] && ($file['appProperties']['p'] ?? '') === $m[1] && $typeOk) {
                $found[] = ['id' => $file['id'], 'name' => $file['name'], 'mimeType' => $file['mimeType'], 'parents' => $file['parents']]
                    + ($isFolder ? [] : ['size' => (string) strlen($file['content'])]);
            }
        }

        return $this->json(200, ['files' => $found]);
    }

    private function create(array $meta, string $content, ?string $id = null): HttpResponse
    {
        $id ??= 'f' . $this->next++;
        $this->files[$id] = [
            'id' => $id,
            'name' => (string) ($meta['name'] ?? ''),
            'mimeType' => (string) ($meta['mimeType'] ?? 'application/octet-stream'),
            'parents' => $meta['parents'] ?? [$this->rootId],
            'appProperties' => $meta['appProperties'] ?? [],
            'content' => $content,
            'trashed' => false,
        ];

        return $this->json(200, ['id' => $id]);
    }

    private function upload(HttpRequest $request, string $path, array $query): HttpResponse
    {
        $fileId = $path === '/upload/drive/v3/files' ? null : substr($path, strlen('/upload/drive/v3/files/'));

        if ($fileId !== null && !isset($this->files[$fileId])) {
            return $this->error(404, 'notFound');
        }

        if (($query['uploadType'] ?? '') === 'resumable') {
            $session = 's' . $this->next++;
            $this->sessions[$session] = [
                'meta' => json_decode((string) $request->body, true) ?? [],
                'fileId' => $fileId,
                'content' => '',
                'total' => (int) ($request->headers['X-Upload-Content-Length'] ?? -1),
            ];

            return new HttpResponse(200, ['location' => 'https://www.googleapis.com/upload-session/' . $session]);
        }

        if (!preg_match('/boundary=([^;]+)/', (string) ($request->headers['Content-Type'] ?? ''), $b)) {
            return $this->error(400, 'badContent');
        }

        $sections = explode('--' . $b[1], (string) $request->body);
        [, $metaPart] = explode("\r\n\r\n", $sections[1], 2);
        [, $mediaPart] = explode("\r\n\r\n", $sections[2], 2);

        return $this->store(json_decode(substr($metaPart, 0, -2), true), substr($mediaPart, 0, -2), $fileId);
    }

    private function chunk(HttpRequest $request, string $session): HttpResponse
    {
        if (!isset($this->sessions[$session])) {
            return $this->error(404, 'notFound');
        }

        if (!preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', (string) ($request->headers['Content-Range'] ?? ''), $r)
            || (int) $r[1] !== strlen($this->sessions[$session]['content'])
            || (int) $r[2] - (int) $r[1] + 1 !== strlen((string) $request->body)) {
            return $this->error(400, 'badRange');
        }

        $this->sessions[$session]['content'] .= (string) $request->body;

        if ((int) $r[2] + 1 < (int) $r[3]) {
            return new HttpResponse(308, ['range' => 'bytes=0-' . $r[2]]);
        }

        $s = $this->sessions[$session];
        unset($this->sessions[$session]);

        return $this->store($s['meta'], $s['content'], $s['fileId']);
    }

    private function store(array $meta, string $content, ?string $fileId): HttpResponse
    {
        if ($fileId === null) {
            return $this->create($meta, $content);
        }

        $this->files[$fileId]['content'] = $content;
        $this->files[$fileId]['mimeType'] = (string) ($meta['mimeType'] ?? $this->files[$fileId]['mimeType']);

        return $this->json(200, ['id' => $fileId]);
    }

    private function file(HttpRequest $request, string $id, array $query): HttpResponse
    {
        if (!isset($this->files[$id]) || $this->files[$id]['trashed'] && $request->method !== 'DELETE') {
            return $this->error(404, 'notFound');
        }

        if ($request->method === 'DELETE') {
            $this->remove($id);

            return new HttpResponse(204);
        }

        if ($request->method === 'GET' && ($query['alt'] ?? '') === 'media') {
            if ($request->sink !== null) {
                fwrite($request->sink, $this->files[$id]['content']);

                return new HttpResponse(200, [], '', strlen($this->files[$id]['content']));
            }

            return new HttpResponse(200, [], $this->files[$id]['content']);
        }

        if ($request->method === 'PATCH') {
            $meta = json_decode((string) $request->body, true) ?? [];

            foreach (['name', 'appProperties', 'trashed'] as $key) {
                if (array_key_exists($key, $meta)) {
                    $this->files[$id][$key] = $meta[$key];
                }
            }

            if (($meta['trashed'] ?? false) === true) {
                $this->trash($id);
            }

            if (isset($query['addParents'])) {
                $this->files[$id]['parents'] = array_values(array_diff($this->files[$id]['parents'], [$query['removeParents'] ?? '']));
                $this->files[$id]['parents'][] = $query['addParents'];
            }

            return $this->json(200, ['id' => $id]);
        }

        return $this->error(400, 'unsupported');
    }

    private function remove(string $id): void
    {
        foreach ($this->files as $childId => $child) {
            if (in_array($id, $child['parents'], true)) {
                $this->remove($childId);
            }
        }

        unset($this->files[$id]);
    }

    private function trash(string $id): void
    {
        $this->files[$id]['trashed'] = true;

        foreach ($this->files as $childId => $child) {
            if (in_array($id, $child['parents'], true)) {
                $this->trash($childId);
            }
        }
    }

    private function json(int $status, array $data): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json'], (string) json_encode($data));
    }

    private function error(int $status, string $reason): HttpResponse
    {
        return $this->json($status, ['error' => ['code' => $status, 'message' => 'x', 'errors' => [['reason' => $reason]]]]);
    }
}
