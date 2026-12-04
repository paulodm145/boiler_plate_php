<?php

namespace App\Http\Client;

use App\Core\Logger;

/**
 * Cliente HTTP de saida (ADR 0002, regra 7): nova tentativa em 429, 5xx e
 * erro de rede, com espera exponencial e jitter, respeitando Retry-After.
 * So repete requisicao repetivel (idempotente ou retryable: true) e que ainda
 * nao gravou bytes no sink (nem quando a conexao cai no meio do download). Devolve a ultima resposta (quem chama olha o
 * status); erro de rede na ultima tentativa vira HttpException. Log sem
 * query string e sem cabecalhos. Sem transporte explicito usa o do processo
 * (Http::transport()), resolvido a cada envio: Http::fake() intercepta tambem
 * um cliente criado antes do fake.
 */
final class HttpClient
{
    public const MAX_DELAY_MS = 30000;

    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private readonly ?Transport $transport = null,
        private readonly int $attempts = 3,
        private readonly int $baseDelayMs = 200,
        ?callable $sleep = null
    ) {
        $this->sleep = $sleep ?? static fn (int $ms) => usleep($ms * 1000);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        for ($attempt = 1; ; $attempt++) {
            $sinkStart = $request->sink !== null ? ftell($request->sink) : false;

            try {
                $response = ($this->transport ?? Http::transport())->send($request);
            } catch (HttpException $failure) {
                // A conexao caiu no meio de um download: repetir duplicaria bytes no stream.
                $wroteToSink = $request->sink !== null && ftell($request->sink) !== $sinkStart;

                if ($attempt >= $this->attempts || !$request->retryable || $wroteToSink) {
                    Logger::warning('Requisicao HTTP falhou.', ['request' => $request->describe(), 'attempts' => $attempt]);
                    throw $failure;
                }

                ($this->sleep)($this->delay($attempt, null));

                continue;
            }

            $transient = $response->status === 429 || $response->status >= 500;

            if (!$transient || !$request->retryable || $response->sinkBytes > 0 || $attempt >= $this->attempts) {
                if ($transient) {
                    Logger::warning('Requisicao HTTP sem sucesso.', ['request' => $request->describe(), 'status' => $response->status, 'attempts' => $attempt]);
                }

                return $response;
            }

            ($this->sleep)($this->delay($attempt, $response->header('retry-after')));
        }
    }

    private function delay(int $attempt, ?string $retryAfter): int
    {
        if ($retryAfter !== null && ctype_digit(trim($retryAfter))) {
            return min((int) trim($retryAfter) * 1000, self::MAX_DELAY_MS);
        }

        $base = $this->baseDelayMs * (2 ** ($attempt - 1));

        return min($base + random_int(0, max(0, $base - 1)), self::MAX_DELAY_MS);
    }
}
