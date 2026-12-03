<?php

declare(strict_types=1);

use App\Core\Config;
use App\Http\Client\FakeTransport;
use App\Http\Client\HttpClient;
use App\Http\Client\HttpResponse;
use App\Storage\GoogleDrive\GoogleAccessToken;
use App\Storage\GoogleDrive\GoogleDriveDisk;
use App\Storage\GoogleDrive\GoogleOAuthFlow;
use App\Storage\StorageException;
use App\Storage\StorageManager;

require_once __DIR__ . '/fakes/FakeDriveApi.php';

echo "\nGoogle Drive\n";

/** @return array{0: string, 1: string} [arquivo JSON da conta de servico, chave publica PEM] */
function googleServiceAccountFixture(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);
    $file = tempDir() . '/conta.json';
    file_put_contents($file, json_encode([
        'type' => 'service_account',
        'client_email' => 'app@projeto.iam.gserviceaccount.com',
        'private_key' => $private,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));

    return [$file, openssl_pkey_get_details($key)['key']];
}

/** Cache em array no lugar do Cache:: (o token nao precisa de banco nos testes). */
function googleArrayCache(array &$store): array
{
    return [
        static function (string $key) use (&$store): ?string {
            return $store[$key] ?? null;
        },
        static function (string $key, string $value, int $seconds) use (&$store): void {
            $store[$key] = $value;
        },
    ];
}

/** @return array<string, mixed> */
function googleDriveTestConfig(array $overrides = []): array
{
    return $overrides + [
        'driver' => 'google',
        'auth' => 'oauth',
        'client_id' => 'cliente.apps.googleusercontent.com',
        'client_secret' => 'segredo-cliente',
        'refresh_token' => 'refresh-segredo',
        'credentials' => '',
        'scope' => '',
        'folder_id' => 'root-folder',
        'shared_drive_id' => '',
        'trash' => false,
        'resumable_threshold' => 5 * 1024 * 1024,
        'chunk_size' => 8 * 1024 * 1024,
    ];
}

function googleDriveFakeDisk(?FakeDriveApi $api = null, array $config = []): GoogleDriveDisk
{
    $api ??= new FakeDriveApi();
    $http = new HttpClient(new FakeTransport($api), 1, 1, static fn () => null);
    $store = [];
    [$get, $put] = googleArrayCache($store);
    $config = googleDriveTestConfig($config);

    return new GoogleDriveDisk('drive', $config, $http, new GoogleAccessToken($config, $http, $get, $put));
}

diskContract('GoogleDriveDisk (API falsa)', fn () => googleDriveFakeDisk());

it('conta de servico: assertion RS256 assinada com a chave do JSON, escopo drive', function (): void {
    [$file, $public] = googleServiceAccountFixture();
    $fake = new FakeTransport([new HttpResponse(200, [], '{"access_token":"tok-1","expires_in":3599}')]);
    $store = [];
    [$get, $put] = googleArrayCache($store);
    $token = new GoogleAccessToken(googleDriveTestConfig(['auth' => 'service_account', 'credentials' => $file]), new HttpClient($fake, 1, 1, fn () => null), $get, $put, static fn () => 1700000000);

    assertSame('tok-1', $token->get());
    parse_str((string) $fake->requests[0]->body, $form);
    assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
    [$header, $payload, $signature] = explode('.', $form['assertion']);
    $decode = static fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));

    assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));
    assertSame(1, openssl_verify($header . '.' . $payload, $decode($signature), $public, OPENSSL_ALGO_SHA256));
    $claims = json_decode($decode($payload), true);
    assertSame('app@projeto.iam.gserviceaccount.com', $claims['iss']);
    assertSame('https://www.googleapis.com/auth/drive', $claims['scope']);
    assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
    assertSame(1700000000 + 3600, $claims['exp']);
});

it('OAuth: refresh token troca por access token, escopo drive.file pedido no consentimento', function (): void {
    $fake = new FakeTransport([new HttpResponse(200, [], '{"access_token":"tok-2","expires_in":3599}')]);
    $store = [];
    [$get, $put] = googleArrayCache($store);
    $token = new GoogleAccessToken(googleDriveTestConfig(), new HttpClient($fake, 1, 1, fn () => null), $get, $put);

    assertSame('tok-2', $token->get());
    parse_str((string) $fake->requests[0]->body, $form);
    assertSame(['grant_type' => 'refresh_token', 'client_id' => 'cliente.apps.googleusercontent.com', 'client_secret' => 'segredo-cliente', 'refresh_token' => 'refresh-segredo'], $form);
    assertContains('scope=https%3A%2F%2Fwww.googleapis.com%2Fauth%2Fdrive.file', GoogleOAuthFlow::authorizationUrl('cliente', 'http://127.0.0.1:8085', GoogleAccessToken::scopeFor(googleDriveTestConfig()), 'estado', 'desafio'));
});

it('token vai para o cache com folga e e reaproveitado; a chave do cache nao leva segredo', function (): void {
    $fake = new FakeTransport([new HttpResponse(200, [], '{"access_token":"tok-3","expires_in":3599}')]);
    $store = [];
    $seconds = null;
    $get = static fn (string $key) => $store[$key] ?? null;
    $put = static function (string $key, string $value, int $ttl) use (&$store, &$seconds): void {
        $store[$key] = $value;
        $seconds = $ttl;
    };
    $config = googleDriveTestConfig();
    $http = new HttpClient($fake, 1, 1, fn () => null);

    assertSame('tok-3', (new GoogleAccessToken($config, $http, $get, $put))->get());
    assertSame('tok-3', (new GoogleAccessToken($config, $http, static fn (string $key) => $store[$key] ?? null, $put))->get());
    assertSame(1, count($fake->requests));
    assertSame(3599 - 300, $seconds);
    assertFalse(str_contains((string) array_key_first($store), 'segredo'));
});

it('falha ao obter token vira StorageException sem o segredo', function (): void {
    $fake = new FakeTransport([new HttpResponse(400, [], '{"error":"invalid_grant"}')]);
    $store = [];
    [$get, $put] = googleArrayCache($store);

    try {
        (new GoogleAccessToken(googleDriveTestConfig(), new HttpClient($fake, 1, 1, fn () => null), $get, $put))->get();
        throw new RuntimeException('deveria ter lancado');
    } catch (StorageException $exception) {
        assertContains('invalid_grant', $exception->getMessage());
        assertFalse(str_contains($exception->getMessage(), 'refresh-segredo'));
    }
});

it('arquivo acima do limite vai por upload resumable em pedacos', function (): void {
    $api = new FakeDriveApi();
    $disk = googleDriveFakeDisk($api, ['resumable_threshold' => 10, 'chunk_size' => 8]);
    $file = tempnam(sys_get_temp_dir(), 'gd');
    file_put_contents($file, '0123456789abcdefghij');

    $disk->put('a/grande.bin', $file);
    $disk->put('a/grande.bin', $file); // sobrescreve no mesmo arquivo

    assertSame(20, $disk->size('a/grande.bin'));
    assertSame(6, count(array_filter($api->log, fn (string $line): bool => str_starts_with($line, 'PUT /upload-session/'))), '3 pedacos por envio');
    assertSame(2, count(array_filter($api->log, fn (string $line): bool => str_ends_with($line, 'resumable'))));
    assertSame(2, $api->liveCount(), 'a pasta "a" e um arquivo so');
});

it('pasta criada uma vez por caminho, arquivos achados por hash e nao por nome', function (): void {
    $api = new FakeDriveApi();
    $disk = googleDriveFakeDisk($api);
    $file = tempnam(sys_get_temp_dir(), 'gd');
    file_put_contents($file, 'x');

    $disk->put('docs/2026/a.txt', $file);
    $disk->put('docs/2026/b.txt', $file);

    $folders = array_filter($api->files, fn (array $f): bool => $f['mimeType'] === FakeDriveApi::FOLDER);
    assertSame(3, count($folders), 'raiz + docs + 2026');
    $names = array_column(array_values(array_filter($api->files, fn (array $f): bool => $f['mimeType'] !== FakeDriveApi::FOLDER)), 'name');
    sort($names);
    assertSame(['a.txt', 'b.txt'], $names, 'o nome no Drive e o ultimo segmento');
});

it('lixeira: delete com trash manda para a lixeira em vez de apagar', function (): void {
    $api = new FakeDriveApi();
    $disk = googleDriveFakeDisk($api, ['trash' => true]);
    $file = tempnam(sys_get_temp_dir(), 'gd');
    file_put_contents($file, 'x');
    $disk->put('a.txt', $file);
    $disk->delete('a.txt');

    assertFalse($disk->exists('a.txt'));
    assertSame(2, count($api->files), 'continua na lixeira');
});

it('mesmo caminho em pastas raiz diferentes nao se mistura', function (): void {
    $api = new FakeDriveApi();
    $api->files['outra-raiz'] = ['id' => 'outra-raiz', 'name' => 'b', 'mimeType' => FakeDriveApi::FOLDER, 'parents' => [], 'appProperties' => [], 'content' => '', 'trashed' => false];
    $file = tempnam(sys_get_temp_dir(), 'gd');
    file_put_contents($file, 'x');
    googleDriveFakeDisk($api)->put('a.txt', $file);

    assertFalse(googleDriveFakeDisk($api, ['folder_id' => 'outra-raiz'])->exists('a.txt'));
});

it('Drive compartilhado: pedidos com supportsAllDrives e lista no drive certo', function (): void {
    $api = new FakeDriveApi();
    $fake = new FakeTransport($api);
    $store = [];
    [$get, $put] = googleArrayCache($store);
    $config = googleDriveTestConfig(['shared_drive_id' => 'drive-1']);
    $http = new HttpClient($fake, 1, 1, fn () => null);
    (new GoogleDriveDisk('drive', $config, $http, new GoogleAccessToken($config, $http, $get, $put)))->exists('a.txt');

    $list = $fake->requests[1]->url;
    assertContains('supportsAllDrives=true', $list);
    assertContains('corpora=drive', $list);
    assertContains('driveId=drive-1', $list);
    assertContains('includeItemsFromAllDrives=true', $list);
});

it('erro da API vira StorageException com o motivo', function (): void {
    $fake = new FakeTransport([
        new HttpResponse(200, [], '{"access_token":"t","expires_in":3599}'),
        new HttpResponse(403, [], '{"error":{"code":403,"errors":[{"reason":"storageQuotaExceeded"}]}}'),
    ]);
    $store = [];
    [$get, $put] = googleArrayCache($store);
    $config = googleDriveTestConfig();
    $http = new HttpClient($fake, 1, 1, fn () => null);

    try {
        (new GoogleDriveDisk('drive', $config, $http, new GoogleAccessToken($config, $http, $get, $put)))->exists('a.txt');
        throw new RuntimeException('deveria ter lancado');
    } catch (StorageException $exception) {
        assertContains('storageQuotaExceeded', $exception->getMessage());
    }
});

it('StorageManager monta o disco google e exige o que cada modo precisa', function (): void {
    try {
        Config::set('filesystems.disks.drive', googleDriveTestConfig());
        assertTrue((new StorageManager())->disk('drive') instanceof GoogleDriveDisk);

        Config::set('filesystems.disks.drive', googleDriveTestConfig(['auth' => 'service_account', 'credentials' => '']));
        assertThrowsClass(InvalidArgumentException::class, fn () => (new StorageManager())->disk('drive'));

        Config::set('filesystems.disks.drive', googleDriveTestConfig(['refresh_token' => '']));
        assertThrowsClass(InvalidArgumentException::class, fn () => (new StorageManager())->disk('drive'));

        Config::set('filesystems.disks.drive', googleDriveTestConfig(['auth' => 'outro']));
        assertThrowsClass(InvalidArgumentException::class, fn () => (new StorageManager())->disk('drive'));
    } finally {
        Config::reset('filesystems');
    }
});

it('fluxo de autorizacao: PKCE S256 e troca do codigo pelo refresh token', function (): void {
    $verifier = GoogleOAuthFlow::codeVerifier();
    assertTrue(strlen($verifier) >= 43);
    assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), GoogleOAuthFlow::codeChallenge($verifier));
    assertSame('abc', GoogleOAuthFlow::codeFromRedirect('http://127.0.0.1:8085/?state=e&code=abc&scope=x', 'e'));
    assertSame(null, GoogleOAuthFlow::codeFromRedirect('http://127.0.0.1:8085/?state=outro&code=abc', 'e'), 'state diferente');

    $fake = new FakeTransport([new HttpResponse(200, [], '{"access_token":"a","refresh_token":"r-1","expires_in":3599}')]);
    $refresh = GoogleOAuthFlow::exchangeCode(new HttpClient($fake, 1, 1, fn () => null), 'cliente', 'segredo', 'http://127.0.0.1:8085', 'abc', $verifier);
    parse_str((string) $fake->requests[0]->body, $form);

    assertSame('r-1', $refresh);
    assertSame('authorization_code', $form['grant_type']);
    assertSame($verifier, $form['code_verifier']);
});
