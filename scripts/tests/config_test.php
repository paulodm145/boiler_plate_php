<?php

declare(strict_types=1);

use App\Core\Config;

echo "\nConfig\n";

/** Pasta de config temporaria com os arquivos dados ($nome => conteudo PHP). */
function configFixture(array $files): string
{
    $dir = tempDir();

    foreach ($files as $name => $php) {
        file_put_contents($dir . '/' . $name . '.php', $php);
    }

    return $dir;
}

it('get le o arquivo pela primeira parte da chave e desce com notacao de ponto', function (): void {
    Config::useDirectory(configFixture(['app' => "<?php return ['url' => 'https://x.com', 'nested' => ['a' => 1]];"]));

    try {
        assertSame('https://x.com', Config::get('app.url'));
        assertSame(1, Config::get('app.nested.a'));
        assertSame(['url' => 'https://x.com', 'nested' => ['a' => 1]], Config::get('app'));
    } finally {
        Config::useDirectory(null);
    }
});

it('chave ou arquivo inexistente devolve o padrao', function (): void {
    Config::useDirectory(configFixture(['app' => "<?php return ['url' => 'x'];"]));

    try {
        assertSame('padrao', Config::get('app.nao_existe', 'padrao'));
        assertSame('padrao', Config::get('nao_existe.chave', 'padrao'));
        assertFalse(Config::has('app.nao_existe'));
        assertTrue(Config::has('app.url'));
    } finally {
        Config::useDirectory(null);
    }
});

it('nome de arquivo com caminho nunca e carregado', function (): void {
    assertSame('padrao', Config::get('../../etc/passwd', 'padrao'));
    assertSame('padrao', Config::get('App.url', 'padrao'));
});

it('o arquivo e lido uma vez por processo ate o reset', function (): void {
    $dir = configFixture(['app' => "<?php return ['v' => 1];"]);
    Config::useDirectory($dir);

    try {
        assertSame(1, Config::get('app.v'));
        file_put_contents($dir . '/app.php', "<?php return ['v' => 2];");
        assertSame(1, Config::get('app.v'), 'cacheado');
        Config::reset('app');
        assertSame(2, Config::get('app.v'));
    } finally {
        Config::useDirectory(null);
    }
});

it('set troca so a chave pedida e o reset volta ao arquivo', function (): void {
    Config::useDirectory(configFixture(['mail' => "<?php return ['transport' => 'smtp', 'smtp' => ['host' => 'a', 'port' => '25']];"]));

    try {
        Config::set('mail.smtp.host', 'b');
        assertSame('b', Config::get('mail.smtp.host'));
        assertSame('25', Config::get('mail.smtp.port'), 'o resto do arquivo continua');
        assertSame('smtp', Config::get('mail.transport'));
        Config::reset();
        assertSame('a', Config::get('mail.smtp.host'));
    } finally {
        Config::useDirectory(null);
    }
});

it('config/app.php converte o .env para os tipos certos', function (): void {
    $keys = ['APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_NAME'];
    $original = array_map(static fn (string $key) => $_ENV[$key] ?? null, array_combine($keys, $keys));

    try {
        $_ENV['APP_ENV'] = ' Production ';
        $_ENV['APP_DEBUG'] = 'true';
        $_ENV['APP_URL'] = 'https://exemplo.com/';
        $_ENV['APP_NAME'] = '';
        Config::reset();

        assertSame('production', config('app.env'));
        assertSame(true, config('app.debug'));
        assertSame('https://exemplo.com', config('app.url'), 'sem barra no fim');
        assertSame('App', config('app.name'), 'nome vazio cai no padrao');
    } finally {
        foreach ($original as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        Config::reset();
    }
});

it('sem APP_ENV, app.env assume producao (na duvida, esconde o que e de dev)', function (): void {
    $original = $_ENV['APP_ENV'] ?? null;
    $originalPut = getenv('APP_ENV');

    try {
        unset($_ENV['APP_ENV']);
        putenv('APP_ENV');
        Config::reset('app');
        assertSame('production', config('app.env'));
    } finally {
        if ($original !== null) {
            $_ENV['APP_ENV'] = $original;
        }

        if ($originalPut !== false) {
            putenv('APP_ENV=' . $originalPut);
        }

        Config::reset('app');
    }
});

it('Env::load descarta a config lida antes do .env (o ErrorHandler sobe primeiro)', function (): void {
    // Env::get le $_ENV e cai no getenv(): o .env carregado pelo runner tambem
    // fez putenv('APP_NAME=...'), entao os dois precisam sair (e voltar).
    $original = $_ENV['APP_NAME'] ?? null;
    $originalProcess = getenv('APP_NAME');

    try {
        unset($_ENV['APP_NAME']);
        putenv('APP_NAME');
        Config::reset();
        assertSame('App', config('app.name'), 'lido antes do .env');

        $env = tempDir() . '/.env';
        file_put_contents($env, "APP_NAME=\"Depois do Env\"\n");
        \App\Core\Env::load($env);

        assertSame('Depois do Env', config('app.name'));
    } finally {
        if ($original === null) {
            unset($_ENV['APP_NAME']);
        } else {
            $_ENV['APP_NAME'] = $original;
        }

        putenv($originalProcess === false ? 'APP_NAME' : 'APP_NAME=' . $originalProcess);
        Config::reset();
    }
});
