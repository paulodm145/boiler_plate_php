<?php

namespace App\Queue;

use InvalidArgumentException;

/** Opcoes do scripts/queue-work.php (--queue, --sleep, --max-jobs, --max-time, --memory). */
final class WorkerOptions
{
    private const INTEGERS = ['sleep' => 'sleep', 'max-jobs' => 'maxJobs', 'max-time' => 'maxTime', 'memory' => 'memory'];

    /**
     * @param list<string> $queues em ordem de prioridade
     * @param int $sleep segundos maximos de espera com a fila vazia
     * @param int $maxJobs sai depois de tantos jobs (0 = sem limite)
     * @param int $maxTime sai depois de tantos segundos (0 = sem limite)
     * @param int $memory sai ao passar de tantos MB
     */
    public function __construct(
        public readonly array $queues = ['default'],
        public readonly int $sleep = 3,
        public readonly int $maxJobs = 0,
        public readonly int $maxTime = 0,
        public readonly int $memory = 128,
    ) {
    }

    /** @param list<string> $argv argumentos sem o nome do script */
    public static function fromArgv(array $argv): self
    {
        $values = ['queues' => ['default'], 'sleep' => 3, 'maxJobs' => 0, 'maxTime' => 0, 'memory' => 128];

        foreach ($argv as $argument) {
            if (preg_match('/^--([a-z-]+)=(.*)$/', (string) $argument, $match) !== 1) {
                throw new InvalidArgumentException('Opcao invalida: ' . $argument . ' (use --nome=valor).');
            }

            [, $name, $value] = $match;

            if ($name === 'queue') {
                $queues = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $queue) => $queue !== ''));

                foreach ($queues as $queue) {
                    if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $queue) !== 1) {
                        throw new InvalidArgumentException('Nome de fila invalido: ' . $queue . '.');
                    }
                }

                if ($queues === []) {
                    throw new InvalidArgumentException('--queue precisa de pelo menos uma fila.');
                }

                $values['queues'] = $queues;
                continue;
            }

            if (!isset(self::INTEGERS[$name])) {
                throw new InvalidArgumentException('Opcao desconhecida: --' . $name . ' (use --queue, --sleep, --max-jobs, --max-time, --memory).');
            }

            if (preg_match('/^\d+$/', $value) !== 1) {
                throw new InvalidArgumentException('--' . $name . ' precisa ser um inteiro >= 0, recebido "' . $value . '".');
            }

            $values[self::INTEGERS[$name]] = (int) $value;
        }

        return new self($values['queues'], max(1, $values['sleep']), $values['maxJobs'], $values['maxTime'], max(1, $values['memory']));
    }
}
