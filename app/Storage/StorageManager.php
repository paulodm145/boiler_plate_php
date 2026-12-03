<?php

namespace App\Storage;

use InvalidArgumentException;

/**
 * Cria e guarda um Disk por nome, a partir de config('filesystems.disks').
 * Singleton no container (app/bindings.php). Novo driver: um case no match.
 */
final class StorageManager
{
    /** @var array<string, Disk> */
    private array $disks = [];

    public function disk(?string $name = null): Disk
    {
        $name ??= (string) config('filesystems.default', 'local');

        return $this->disks[$name] ??= $this->make($name);
    }

    /** Troca um disco por outro (testes). */
    public function set(string $name, Disk $disk): void
    {
        $this->disks[$name] = $disk;
    }

    private function make(string $name): Disk
    {
        $config = config('filesystems.disks.' . $name);

        if (!is_array($config)) {
            throw new InvalidArgumentException("Disco \"{$name}\" nao esta em config/filesystems.php.");
        }

        $driver = (string) ($config['driver'] ?? '');

        return match ($driver) {
            'local' => new LocalDisk((string) ($config['root'] ?? ''), $name),
            default => throw new InvalidArgumentException("Driver \"{$driver}\" do disco \"{$name}\" nao existe."),
        };
    }
}
