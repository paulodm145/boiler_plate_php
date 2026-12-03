<?php

namespace App\Storage;

/**
 * Onde um arquivo guardado mora: disco local, S3 ou Google Drive (ADR 0002).
 * Caminhos relativos, gravados na linha junto com o nome do disco; todo
 * Adapter recusa caminho inseguro (StoragePath::assertSafe). Arquivo que nao
 * existe nao e excecao; falha inesperada (disco cheio, rede, credencial) e
 * StorageException ou outra RuntimeException.
 *
 * O que so alguns discos sabem fazer fica em interfaces separadas:
 * LocalPaths (caminho no servidor) e TemporaryUrls (link assinado).
 */
interface Disk
{
    /** Nome do disco na config ("local", "s3"...), gravado na linha. */
    public function name(): string;

    /**
     * Copia o arquivo local $localFile para $path (sobrescreve); o arquivo local fica.
     *
     * @param array{mime?: string} $options
     */
    public function put(string $path, string $localFile, array $options = []): void;

    public function exists(string $path): bool;

    /** Tamanho em bytes, ou null se nao existe. */
    public function size(string $path): ?int;

    /** Apagar o que nao existe nao e erro. */
    public function delete(string $path): void;

    /** false se a origem nao existe ou nao deu para mover (a origem fica). */
    public function move(string $from, string $to): bool;

    /** Apaga tudo sob a pasta $prefix (inexistente e ignorada). */
    public function deleteDirectory(string $prefix): void;

    /** Copia o conteudo para $stream (ex.: php://output). false se o arquivo nao existe. */
    public function writeTo(string $path, $stream): bool;

    /** Baixa para um arquivo temporario local (quem chama apaga). null se nao existe. */
    public function download(string $path): ?string;
}
