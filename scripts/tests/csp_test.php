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

/**
 * Problemas de CSP num trecho de view: <script> sem atributo nonce, handler on*= e
 * href="javascript:". Os blocos <?php ... ?> viram um marcador antes da busca, senao o
 * "?>" de um <?= ... ?> encerraria a tag no meio e esconderia o que vem depois.
 */
function cspProblems(string $html): array
{
    $html = (string) preg_replace('/<\?(?:php|=)?.*?\?>/s', 'PHP', $html);
    $problems = [];

    preg_match_all('#<script\b[^>]*>#i', $html, $scripts);

    foreach ($scripts[0] as $tag) {
        if (preg_match('#\snonce\s*=#i', $tag) !== 1) {
            $problems[] = $tag;
        }
    }

    preg_match_all('#<[a-z][^>]*>#i', $html, $tags);

    foreach ($tags[0] as $tag) {
        if (preg_match('#\son[a-z]+\s*=#i', $tag) === 1 || preg_match('#\shref\s*=\s*["\']?\s*javascript:#i', $tag) === 1) {
            $problems[] = $tag;
        }
    }

    return $problems;
}

it('a varredura pega handler depois de um <?= ?> e script com nonce falso', function (): void {
    assertSame(1, count(cspProblems('<input class="form-control<?= Form::invalid(\'x\') ?>" onchange="go()">')));
    assertSame(1, count(cspProblems('<script data-x="nonce=1">x</script>')));
    assertSame(0, count(cspProblems('<script src="<?= $u ?>" nonce="<?= e(csp_nonce()) ?>"></script>')));
    assertSame(1, count(cspProblems('<SCRIPT\n src="a.js"></SCRIPT>')));
    assertSame(1, count(cspProblems('<a href="javascript:alert(1)">x</a>')));
    assertSame(0, count(cspProblems('<button data-confirm="Sair?" class="btn">Sair</button>')));
});

it('nenhuma view tem script sem nonce, handler on*= ou href javascript:', function (): void {
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app/Views', FilesystemIterator::SKIP_DOTS));
    $problems = [];

    foreach ($views as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $name = str_replace(dirname(__DIR__, 2) . '/', '', $file->getPathname());

        foreach (cspProblems((string) file_get_contents($file->getPathname())) as $problem) {
            $problems[] = $name . ': ' . $problem;
        }
    }

    assertSame([], $problems, 'scripts sem nonce ou handlers inline');
});

it('o head do admin publica o token CSRF para o JavaScript', function (): void {
    assertContains('name="csrf-token"', (string) file_get_contents(dirname(__DIR__, 2) . '/app/Views/admin/partials/head.php'));
});
