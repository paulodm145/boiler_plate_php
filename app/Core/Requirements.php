<?php

namespace App\Core;

use App\Database\Drivers;

class Requirements
{
    private const MINIMUM_PHP = '8.2.0';

    private $rootPath;

    public function __construct(string $rootPath)
    {
        $this->rootPath = rtrim($rootPath, DIRECTORY_SEPARATOR);
    }

    public function check(): array
    {
        return [
            $this->phpVersion(),
            $this->databaseDriver(),
            $this->extension('pdo_mysql', false),
            $this->extension('pdo_pgsql', false),
            $this->extension('mbstring', true),
            $this->extension('dom', true),
            // Nao fatais: sem elas so a exportacao em Excel (zip) e a checagem de tipo dos uploads (fileinfo) param.
            $this->extension('zip', false),
            $this->extension('fileinfo', false),
            // Informativas: valem para o PHP do CLI, que roda o worker (scripts/doctor.php confere la).
            $this->extension('pcntl', false, 'Necessario para o worker (CLI). Confira com php scripts/doctor.php.'),
            $this->extension('posix', false, 'Necessario para o worker (CLI). Confira com php scripts/doctor.php.'),
            $this->extension('redis', false, 'So se CACHE_DRIVER, QUEUE_DRIVER ou LOCK_DRIVER for redis (extensao phpredis).'),
            $this->writable($this->rootPath, 'Raiz gravavel', 'Necessario para gravar o arquivo .env.', true),
            $this->writable($this->rootPath . '/storage/uploads', 'Pasta storage/uploads gravavel', 'Guarda anexos e uploads da aplicacao.', false),
        ];
    }

    public function passes(): bool
    {
        foreach ($this->check() as $item) {
            if ($item['fatal'] && !$item['ok']) {
                return false;
            }
        }

        return true;
    }

    private function phpVersion(): array
    {
        $ok = version_compare(PHP_VERSION, self::MINIMUM_PHP, '>=');

        return [
            'label' => 'PHP ' . self::MINIMUM_PHP . ' ou superior',
            'ok' => $ok,
            'detail' => 'Versao encontrada: ' . PHP_VERSION,
            'fatal' => true,
        ];
    }

    // Basta um driver PDO habilitado; os itens de cada driver sao so informativos.
    private function databaseDriver(): array
    {
        $available = [];

        foreach (Drivers::SUPPORTED as $driver) {
            if (extension_loaded($driver['extension'])) {
                $available[] = $driver['label'];
            }
        }

        return [
            'label' => 'Extensao pdo_mysql ou pdo_pgsql',
            'ok' => $available !== [],
            'detail' => $available !== []
                ? 'Disponivel para: ' . implode(', ', $available) . '.'
                : 'Habilite pdo_mysql (MySQL) ou pdo_pgsql (PostgreSQL) no painel da hospedagem.',
            'fatal' => true,
        ];
    }

    private function extension(string $name, bool $fatal, ?string $missingDetail = null): array
    {
        $ok = extension_loaded($name);

        return [
            'label' => 'Extensao ' . $name,
            'ok' => $ok,
            'detail' => $ok ? 'Disponivel.' : ($missingDetail ?? 'Habilite a extensao ' . $name . ' no painel da hospedagem.'),
            'fatal' => $fatal,
        ];
    }

    private function writable(string $path, string $label, string $why, bool $fatal): array
    {
        $ok = is_dir($path) && is_writable($path);
        $detail = $why;

        if (!is_dir($path)) {
            $detail = 'A pasta nao existe. ' . $why;
        } elseif (!$ok) {
            $detail = 'Sem permissao de escrita. Ajuste para 755 no cliente FTP. ' . $why;
        }

        return [
            'label' => $label,
            'ok' => $ok,
            'detail' => $detail,
            'fatal' => $fatal,
        ];
    }
}
