<?php

declare(strict_types=1);

echo "\nRegra: .env so em config/\n";

it('Env::get so aparece em config/*.php (o resto usa config())', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [$root . '/routes.php', $root . '/schedule.php', $root . '/app/bindings.php'];
    $directories = [$root . '/app', $root . '/public'];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    // Env.php define o metodo; Config.php so o cita no comentario.
    $allowed = [$root . '/app/Core/Env.php', $root . '/app/Core/Config.php'];
    $offenders = [];

    foreach ($files as $path) {
        if (in_array($path, $allowed, true) || !is_file($path)) {
            continue;
        }

        if (preg_match('/\bEnv::get\s*\(|\bgetenv\s*\(|\$_ENV\s*\[/', (string) file_get_contents($path)) === 1) {
            $offenders[] = substr($path, strlen($root) + 1);
        }
    }

    assertSame([], $offenders, 'leia o valor por config(); a variavel do .env entra num config/*.php');
});
