<?php

namespace App\Storage;

use App\Storage\GoogleDrive\GoogleDriveDisk;
use App\Storage\S3\S3Client;
use App\Storage\S3\S3Disk;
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
            's3' => new S3Disk($name, new S3Client($this->require($name, $config, ['key', 'secret', 'region', 'bucket']))),
            'google' => new GoogleDriveDisk($name, $this->require($name, $config, $this->googleKeys($name, $config))),
            default => throw new InvalidArgumentException("Driver \"{$driver}\" do disco \"{$name}\" nao existe."),
        };
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function googleKeys(string $name, array $config): array
    {
        return match ($config['auth'] ?? '') {
            'service_account' => ['folder_id', 'credentials'],
            'oauth' => ['folder_id', 'client_id', 'client_secret', 'refresh_token'],
            default => throw new InvalidArgumentException("Disco \"{$name}\": auth deve ser service_account ou oauth."),
        };
    }

    /**
     * Confere as chaves obrigatorias sem citar os valores (sao credenciais).
     *
     * @param array<string, mixed> $config
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function require(string $name, array $config, array $keys): array
    {
        $missing = array_values(array_filter($keys, static fn (string $key): bool => trim((string) ($config[$key] ?? '')) === ''));

        if ($missing !== []) {
            throw new InvalidArgumentException("Disco \"{$name}\" sem configuracao: " . implode(', ', $missing) . '.');
        }

        return $config;
    }
}
