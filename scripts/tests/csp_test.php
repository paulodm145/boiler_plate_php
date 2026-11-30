<?php

declare(strict_types=1);

use App\Http\Csp;
use App\Http\SecurityHeaders;

echo "\nCSP com nonce\n";

it('nonce e estavel na requisicao e tem 128 bits em base64', function (): void {
    Csp::reset();
    $nonce = Csp::nonce();

    assertSame($nonce, Csp::nonce());
    assertSame($nonce, csp_nonce());
    assertSame(1, preg_match('#^[A-Za-z0-9+/]{22}==$#', $nonce));
    Csp::reset();
    assertFalse($nonce === Csp::nonce());
});

it('o CSP so libera scripts com o nonce da resposta', function (): void {
    $csp = SecurityHeaders::headersFor(false, 'abc')['Content-Security-Policy'];

    assertContains("script-src 'nonce-abc' 'strict-dynamic'", $csp);
    assertContains("object-src 'none'", $csp);
    assertContains("form-action 'self'", $csp);
});

it('nenhuma view tem script sem nonce nem handler inline on*=', function (): void {
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app/Views', FilesystemIterator::SKIP_DOTS));
    $problems = [];

    foreach ($views as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $html = (string) file_get_contents($file->getPathname());
        $name = str_replace(dirname(__DIR__, 2) . '/', '', $file->getPathname());

        preg_match_all('#<script\b[^>]*>#i', $html, $tags);

        foreach ($tags[0] as $tag) {
            if (stripos($tag, 'nonce=') === false) {
                $problems[] = $name . ': ' . $tag;
            }
        }

        if (preg_match_all('#<[a-z][^>]*\son[a-z]+\s*=#i', $html, $handlers)) {
            foreach ($handlers[0] as $handler) {
                $problems[] = $name . ': ' . trim($handler);
            }
        }
    }

    assertSame([], $problems, 'scripts sem nonce ou handlers inline');
});

it('o head do admin publica o token CSRF para o JavaScript', function (): void {
    assertContains('name="csrf-token"', (string) file_get_contents(dirname(__DIR__, 2) . '/app/Views/admin/partials/head.php'));
});
