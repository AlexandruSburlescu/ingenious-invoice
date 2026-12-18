<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Modules\Invoices\Application\Ports\ClockInterface;

/**
 * Laravel's clock, in UTC: respects Carbon's test time (travel()), unlike `new DateTimeImmutable()`.
 */
final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return CarbonImmutable::now('UTC')->toDateTimeImmutable();
    }
}
