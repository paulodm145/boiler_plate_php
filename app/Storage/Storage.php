<?php

namespace App\Storage;

/**
 * Fachada dos discos:
 *
 *     Storage::disk('s3')->put('contratos/2026/12/x.pdf', $arquivoLocal, ['mime' => 'application/pdf']);
 *     Storage::disk($linha['disk'])->exists($linha['path']);
 *
 * Sem nome, usa config('filesystems.default'). Testes: Storage::swap('s3', $disco)
 * e Storage::reset() no finally.
 */
final class Storage
{
    private static ?StorageManager $manager = null;

    private function __construct()
    {
    }

    public static function disk(?string $name = null): Disk
    {
        return self::manager()->disk($name);
    }

    public static function swap(string $name, Disk $disk): void
    {
        self::$manager ??= new StorageManager();
        self::$manager->set($name, $disk);
    }

    public static function reset(): void
    {
        self::$manager = null;
    }

    private static function manager(): StorageManager
    {
        return self::$manager ??= app(StorageManager::class);
    }
}
