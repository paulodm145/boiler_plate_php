<?php

namespace App\Storage;

/** Disco cujos arquivos estao no proprio servidor (so o LocalDisk). */
interface LocalPaths
{
    /** Caminho absoluto no servidor, para o que precisa de arquivo local (ex.: processar imagem). */
    public function absolutePath(string $path): string;
}
