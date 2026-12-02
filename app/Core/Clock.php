<?php

declare(strict_types=1);

namespace App\Core;

use LogicException;

/**
 * Relogio injetavel (timestamp Unix, UTC). Em producao, Clock::system();
 * nos testes, Clock::fixed($ts) e advance(), sem sleep.
 */
final class Clock
{
    private function __construct(private ?int $fixed)
    {
    }

    public static function system(): self
    {
        return new self(null);
    }

    public static function fixed(int $timestamp): self
    {
        return new self($timestamp);
    }

    public function now(): int
    {
        return $this->fixed ?? time();
    }

    public function advance(int $seconds): void
    {
        if ($this->fixed === null) {
            throw new LogicException('Clock: so o relogio fixo pode avancar.');
        }

        $this->fixed += $seconds;
    }
}
