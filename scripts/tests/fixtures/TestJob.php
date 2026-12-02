<?php

declare(strict_types=1);

use App\Queue\Job;

/** Job de teste: registra cada execucao e lanca se data['fail'] for true. */
final class QueueTestJob extends Job
{
    public int $tries = 3;
    public array $backoff = [10, 60];

    /** @var list<array> */
    public static array $handled = [];

    /** @var list<string> */
    public static array $failures = [];

    public function handle(): void
    {
        if ($this->data()['fail'] ?? false) {
            throw new RuntimeException('job de teste falhou');
        }

        self::$handled[] = $this->data();
    }

    public function failed(Throwable $error): void
    {
        self::$failures[] = $error->getMessage();
    }
}
