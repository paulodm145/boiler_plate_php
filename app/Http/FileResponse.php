<?php

namespace App\Http;

use App\Core\ErrorPage;
use App\Helpers\ContentDisposition;
use App\Storage\MimeTypes;
use App\Storage\StoredFile;
use App\Storage\TemporaryUrls;
use DateTimeImmutable;

/**
 * O unico que manda um arquivo guardado ao navegador. nosniff + CSP com sandbox:
 * mesmo que um arquivo engane o finfo, o navegador nao executa nada dele; e so
 * imagem raster e PDF abrem inline (MimeTypes::INLINE_SAFE) -- SVG e HTML
 * sempre baixam. Quem chama ja conferiu a permissao.
 *
 * Padrao: proxy (o arquivo passa pela aplicacao). Com redirect: true e um disco
 * que gera link assinado (S3), responde 302 para um link de 5 minutos que forca
 * o mesmo Content-Type e Content-Disposition (ADR 0002, regra 4).
 */
final class FileResponse
{
    public const NO_CACHE = 'private, max-age=0, must-revalidate';

    private const CONTENT_SECURITY_POLICY = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";

    private function __construct()
    {
    }

    public const REDIRECT_SECONDS = 300;

    public static function send(StoredFile $file, string $cacheControl = self::NO_CACHE, bool $redirect = false): void
    {
        $location = $redirect ? self::redirectLocation($file) : null;

        if ($location !== null) {
            if (!headers_sent()) {
                header('Cache-Control: no-store');
                header('Location: ' . $location, true, 302);
            }

            return;
        }

        // Um pedido so ao disco (num disco remoto, cada consulta e uma ida a rede).
        $size = $file->disk->size($file->path);

        if ($size === null) {
            ErrorPage::notFound();

            return;
        }

        $file = new StoredFile($file->disk, $file->path, $file->mimeType, $file->downloadName, $file->inline, $size);

        if (!headers_sent()) {
            foreach (self::headersFor($file, $cacheControl) as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        $output = fopen('php://output', 'wb');
        $file->disk->writeTo($file->path, $output);
        fclose($output);
    }

    /** Link assinado para o arquivo, ou null se o disco nao gera link. */
    public static function redirectLocation(StoredFile $file, ?DateTimeImmutable $now = null): ?string
    {
        if (!$file->disk instanceof TemporaryUrls) {
            return null;
        }

        $inline = $file->inline && MimeTypes::isInlineSafe($file->mimeType);
        $expiresAt = ($now ?? new DateTimeImmutable())->modify('+' . self::REDIRECT_SECONDS . ' seconds');

        return $file->disk->temporaryUrl($file->path, $expiresAt, $file->mimeType, ContentDisposition::header($file->downloadName, $inline));
    }

    /** @return array<string, string> */
    public static function headersFor(StoredFile $file, string $cacheControl): array
    {
        $inline = $file->inline && MimeTypes::isInlineSafe($file->mimeType);
        $headers = [
            'Content-Type' => $file->mimeType,
            'Content-Disposition' => ContentDisposition::header($file->downloadName, $inline),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
            'Cache-Control' => $cacheControl,
        ];
        $size = $file->size ?? $file->disk->size($file->path);

        if ($size !== null) {
            $headers['Content-Length'] = (string) $size;
        }

        return $headers;
    }
}
