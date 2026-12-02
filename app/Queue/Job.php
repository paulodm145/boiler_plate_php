<?php

namespace App\Queue;

use Throwable;

/**
 * Base dos jobs. O job recebe so dados simples (JSON) no construtor e e
 * recriado no worker com `new Classe($data)`, nunca com unserialize().
 *
 *     final class GenerateReportJob extends Job
 *     {
 *         public int $tries = 3;
 *         public array $backoff = [10, 60, 300];
 *         public int $timeout = 120;   // menor que config('queue.retry_after')
 *
 *         public function handle(): void { ... $this->data()['report_uuid'] ... }
 *     }
 *
 *     Queue::push(new GenerateReportJob(['report_uuid' => $uuid]));
 */
abstract class Job
{
    /** Tentativas no total, contando a primeira. */
    public int $tries = 1;

    /** Segundos de espera antes da tentativa seguinte, por tentativa; o ultimo se repete. */
    public array $backoff = [0];

    /** Segundos maximos de execucao; estourou, o worker morre e o job volta pela reserva vencida. */
    public int $timeout = 60;

    public function __construct(private array $data = [])
    {
    }

    abstract public function handle(): void;

    /** Chamado depois da ultima tentativa falhar. */
    public function failed(Throwable $error): void
    {
    }

    public function data(): array
    {
        return $this->data;
    }

    /** Espera antes de tentar de novo, depois da tentativa $attempt (comeca em 1). */
    public function backoffFor(int $attempt): int
    {
        if ($this->backoff === []) {
            return 0;
        }

        $values = array_values($this->backoff);

        return max(0, (int) ($values[$attempt - 1] ?? $values[count($values) - 1]));
    }

    /** Recria o job do payload. So instancia subclasses de Job. */
    public static function fromReserved(ReservedJob $reserved): self
    {
        $decoded = json_decode($reserved->payload, true);

        if (!is_array($decoded)) {
            throw new InvalidJobPayload('Payload do job ' . $reserved->id . ' nao e JSON valido.');
        }

        $class = $decoded['job'] ?? null;
        $data = $decoded['data'] ?? null;

        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, self::class)) {
            throw new InvalidJobPayload('Classe de job invalida no payload: ' . (is_string($class) ? $class : get_debug_type($class)) . '.');
        }

        if (!is_array($data)) {
            throw new InvalidJobPayload('Dados do job ' . $class . ' nao sao um array.');
        }

        return new $class($data);
    }
}
