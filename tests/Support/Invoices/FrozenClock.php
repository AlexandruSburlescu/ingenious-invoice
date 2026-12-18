<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use DateTimeImmutable;
use Modules\Invoices\Application\Ports\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public function __construct(
        private DateTimeImmutable $now = new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
