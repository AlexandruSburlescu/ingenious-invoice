<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Ports;

use DateTimeImmutable;

/**
 * "Now", injected, so time-based rules (retry after 15 minutes) are testable without sleeping.
 */
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
