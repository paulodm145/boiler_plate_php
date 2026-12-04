<?php

namespace App\Http\Client;

/**
 * Transporte de verdade, sobre a extensao curl. Corpo em arquivo via
 * CURLOPT_INFILE (nao carrega na memoria); resposta 2xx com sink vai direto
 * ao stream; erro fica no corpo. Verifica TLS sempre e nunca segue redirect
 * (ADR 0003). Unica classe que chama curl_*.
 */
final class CurlTransport implements Transport
{
    public function __construct(
        private readonly int $timeoutSeconds = 60,
        private readonly int $connectTimeoutSeconds = 10,
        private readonly string $userAgent = ''
    ) {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $handle = curl_init();
        $headers = [];
        $body = '';
        $sinkBytes = 0;
        $input = null;

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $this->headerLines($request),
            CURLOPT_TIMEOUT => $request->timeout ?? $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $request->connectTimeout ?? $this->connectTimeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = []; // 100 Continue e afins: fica so o ultimo bloco
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($request, &$body, &$sinkBytes): int {
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

                if ($request->sink !== null && $status >= 200 && $status < 300) {
                    $written = fwrite($request->sink, $chunk);
                    $sinkBytes += (int) $written;

                    return (int) $written;
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ];

        if ($request->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        } elseif ($request->bodyFile !== null) {
            $input = @fopen($request->bodyFile, 'rb');

            if ($input === false) {
                curl_close($handle);
                throw new HttpException('Arquivo do corpo nao pode ser lido.');
            }

            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $input;
            $options[CURLOPT_INFILESIZE] = (int) filesize($request->bodyFile);
        }

        curl_setopt_array($handle, $options);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($input !== null) {
            fclose($input);
        }

        if ($ok === false || $status === 0) {
            throw new HttpException($request->describe() . ' falhou: ' . $this->sanitize($error));
        }

        return new HttpResponse($status, $headers, $body, $sinkBytes);
    }

    /** @return list<string> */
    private function headerLines(HttpRequest $request): array
    {
        $lines = ['Expect:']; // sem 100-continue

        foreach ($request->headers as $name => $value) {
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }

        $names = array_map('strtolower', array_keys($request->headers));

        if ($this->userAgent !== '' && !in_array('user-agent', $names, true)) {
            $lines[] = 'User-Agent: ' . str_replace(["\r", "\n"], '', $this->userAgent);
        }

        $hasBody = $request->body !== null || $request->bodyFile !== null;

        if (!$hasBody && !in_array($request->method, ['GET', 'HEAD'], true)) {
            $lines[] = 'Content-Length: 0';
        }

        // Sem isto o curl manda x-www-form-urlencoded e o servidor pode tratar o corpo como formulario.
        if ($hasBody && !in_array('content-type', $names, true)) {
            $lines[] = 'Content-Type: application/octet-stream';
        }

        return $lines;
    }

    /** Mensagem do curl pode citar a URL inteira. */
    private function sanitize(string $error): string
    {
        return (string) preg_replace('#(https?://[^\s?]+)\?\S*#i', '$1', $error);
    }
}
