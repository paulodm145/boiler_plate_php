<?php

declare(strict_types=1);

echo "\nRegra: HTTP de saida so pelo App\\Http\\Client (ADR 0003)\n";

it('curl_*, fsockopen, stream_socket_client e URL http(s) em funcao de arquivo so no CurlTransport', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [$root . '/routes.php', $root . '/schedule.php'];

    foreach ([$root . '/app', $root . '/config', $root . '/public'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    // scripts/*.php no primeiro nivel (os testes em scripts/tests usam o FakeTransport).
    $files = array_merge($files, glob($root . '/scripts/*.php') ?: []);

    // O runner sobe e sonda servidores locais de teste (php -S, MinIO).
    $allowed = [$root . '/app/Http/Client/CurlTransport.php', $root . '/scripts/test_install.php'];
    $pattern = '/\bcurl_[a-z_]+\s*\(|\bfsockopen\s*\(|\bstream_socket_client\s*\(|\b(?:file_get_contents|fopen|file|readfile|copy)\s*\(\s*[\'"]https?:\/\//i';
    $offenders = [];

    foreach ($files as $path) {
        if (in_array($path, $allowed, true) || !is_file($path)) {
            continue;
        }

        if (preg_match($pattern, (string) file_get_contents($path)) === 1) {
            $offenders[] = substr($path, strlen($root) + 1);
        }
    }

    assertSame([], $offenders, 'use Http:: (App\Http\Client); veja docs/adr/0003-requisicoes-http-de-saida.md');
});
