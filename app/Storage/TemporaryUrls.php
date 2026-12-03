<?php

namespace App\Storage;

use DateTimeInterface;

/**
 * Disco que sabe gerar um link assinado e temporario (S3). O link forca o
 * Content-Type e o Content-Disposition, para o navegador tratar o arquivo como
 * o FileResponse trataria (ADR 0002, regra 4).
 */
interface TemporaryUrls
{
    /** Validade maxima de um link (segundos). */
    public const MAX_SECONDS = 900;

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, string $mimeType, string $contentDisposition): string;
}
