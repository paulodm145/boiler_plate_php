<?php

namespace App\Core;

use App\Helpers\Arr;

/**
 * Configuracao da aplicacao, no estilo do config() do Laravel: cada arquivo
 * config/<nome>.php devolve um array e e lido uma vez por processo, na primeira
 * vez que uma chave dele e pedida.
 *
 *     Config::get('app.url');                 // config/app.php, chave url
 *     Config::get('mail.smtp.host', '');      // notacao de ponto desce nos arrays
 *     config('app.debug');                    // atalho global (app/functions.php)
 *
 * Regra do projeto: o .env so e lido dentro de config/*.php (Env::get). O
 * resto do codigo pede o valor aqui, ja convertido para o tipo certo
 * (bool, int), e os testes trocam com Config::set() sem mexer no ambiente.
 */
final class Config
{
    /** @var array<string, array> arquivos ja carregados, por nome */
    private static array $items = [];

    private static ?string $directory = null;

    private function __construct()
    {
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        [$file, $path] = self::split($key);

        if (!self::load($file)) {
            return $default;
        }

        return $path === null ? self::$items[$file] : Arr::get(self::$items[$file], $path, $default);
    }

    public static function has(string $key): bool
    {
        $missing = new \stdClass();

        return self::get($key, $missing) !== $missing;
    }

    /**
     * Troca um valor so neste processo (testes, instalador). O arquivo e
     * carregado antes, para o resto das chaves dele continuar valendo.
     */
    public static function set(string $key, mixed $value): void
    {
        [$file, $path] = self::split($key);
        self::load($file);

        if ($path === null) {
            self::$items[$file] = is_array($value) ? $value : [];

            return;
        }

        self::$items[$file] ??= [];
        Arr::set(self::$items[$file], $path, $value);
    }

    /** Esquece o que foi lido (ou trocado): a proxima leitura volta aos arquivos. Sem $file, esquece tudo. */
    public static function reset(?string $file = null): void
    {
        if ($file === null) {
            self::$items = [];

            return;
        }

        unset(self::$items[$file]);
    }

    /** Pasta dos arquivos de configuracao; padrao config/ na raiz do projeto. Para testes. */
    public static function useDirectory(?string $directory): void
    {
        self::$directory = $directory === null ? null : rtrim($directory, '/');
        self::$items = [];
    }

    /** @return array{0: string, 1: ?string} */
    private static function split(string $key): array
    {
        $parts = explode('.', $key, 2);

        return [$parts[0], $parts[1] ?? null];
    }

    private static function load(string $file): bool
    {
        if (array_key_exists($file, self::$items)) {
            return true;
        }

        // So nome simples: a chave nunca vira caminho de arquivo arbitrario.
        if (preg_match('/^[a-z0-9_]+$/', $file) !== 1) {
            return false;
        }

        $path = (self::$directory ?? dirname(__DIR__, 2) . '/config') . '/' . $file . '.php';

        if (!is_file($path)) {
            return false;
        }

        $values = require $path;
        self::$items[$file] = is_array($values) ? $values : [];

        return true;
    }
}
