<?php

declare(strict_types=1);

/*
 * Gera o refresh token do Google Drive no modo oauth (GOOGLE_DRIVE_AUTH=oauth).
 *
 *     php scripts/drive-authorize.php [disco] [--folder="Nome da pasta"]
 *
 * Usa GOOGLE_DRIVE_CLIENT_ID/SECRET do disco (padrao "google"), mostra a URL de
 * consentimento e pede a URL em que o navegador parou (http://127.0.0.1:8085/?...,
 * pagina de erro e normal: so o endereco importa). Com --folder, cria a pasta da
 * aplicacao (necessario com o escopo drive.file, que so enxerga o que o app criou).
 * Mostra as linhas para o .env; nao grava nada.
 */

use App\Http\Client\HttpClient;
use App\Http\Client\HttpRequest;
use App\Storage\GoogleDrive\GoogleAccessToken;
use App\Storage\GoogleDrive\GoogleOAuthFlow;

require __DIR__ . '/bootstrap.php';

$disk = 'google';
$folderName = null;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--folder=')) {
        $folderName = trim(substr($arg, 9));
    } elseif (!str_starts_with($arg, '--')) {
        $disk = $arg;
    }
}

$config = config('filesystems.disks.' . $disk);

if (!is_array($config) || ($config['driver'] ?? '') !== 'google' || ($config['client_id'] ?? '') === '' || ($config['client_secret'] ?? '') === '') {
    fwrite(STDERR, "Disco \"{$disk}\" precisa ser google com GOOGLE_DRIVE_CLIENT_ID e GOOGLE_DRIVE_CLIENT_SECRET no .env.\n");
    exit(2);
}

$config['auth'] = 'oauth';
$redirect = 'http://127.0.0.1:8085';
$verifier = GoogleOAuthFlow::codeVerifier();
$state = bin2hex(random_bytes(16));
$scope = GoogleAccessToken::scopeFor($config);

echo "1. Abra no navegador e autorize com a conta Google dona dos arquivos:\n\n";
echo GoogleOAuthFlow::authorizationUrl((string) $config['client_id'], $redirect, $scope, $state, GoogleOAuthFlow::codeChallenge($verifier)), "\n\n";
echo "2. Cole aqui a URL em que o navegador parou ({$redirect}/?...):\n> ";

$code = GoogleOAuthFlow::codeFromRedirect((string) fgets(STDIN), $state);

if ($code === null) {
    fwrite(STDERR, "URL sem codigo ou de outra autorizacao (state diferente). Rode de novo.\n");
    exit(1);
}

$http = new HttpClient();

try {
    $refresh = GoogleOAuthFlow::exchangeCode($http, (string) $config['client_id'], (string) $config['client_secret'], $redirect, $code, $verifier);
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}

echo "\nAcrescente ao .env:\n\nGOOGLE_DRIVE_AUTH=oauth\nGOOGLE_DRIVE_REFRESH_TOKEN={$refresh}\n";

if ($folderName !== null && $folderName !== '') {
    $config['refresh_token'] = $refresh;
    $token = (new GoogleAccessToken($config, $http, static fn () => null, static fn () => null))->get();
    $response = $http->send(new HttpRequest('POST', 'https://www.googleapis.com/drive/v3/files?fields=id', [
        'Authorization' => 'Bearer ' . $token,
        'Content-Type' => 'application/json; charset=UTF-8',
    ], (string) json_encode(['name' => $folderName, 'mimeType' => 'application/vnd.google-apps.folder'], JSON_UNESCAPED_UNICODE)));
    $id = $response->json()['id'] ?? null;

    if (!$response->successful() || !is_string($id)) {
        fwrite(STDERR, "Nao criou a pasta (HTTP {$response->status}).\n");
        exit(1);
    }

    echo "GOOGLE_DRIVE_FOLDER_ID={$id}\n";
}

echo "\nGuarde o refresh token como senha: quem o tem le e grava no Drive dessa conta.\n";
