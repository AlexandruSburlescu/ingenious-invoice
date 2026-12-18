<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Wiring;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Modules\Invoices\Application\Ports\ClockInterface;
use Modules\Invoices\Infrastructure\Support\SystemClock;
use Tests\TestCase;

/**
 * Guards a real bug: a clock built on `new DateTimeImmutable()` ignores Laravel's
 * test time, so every time-based rule (retry after 15 minutes) would silently
 * run on the wall clock in tests and in any frozen-time tooling.
 */
final class ClockTest extends TestCase
{
    private function clock(): ClockInterface
    {
        return $this->app->make(ClockInterface::class);
    }

    public function testTheClockPortUsesLaravelsClock(): void
    {
        self::assertInstanceOf(SystemClock::class, $this->clock());
    }

    public function testItFollowsFrozenAndTravelledTime(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-01 12:00:00', 'UTC'));
        self::assertEquals(new DateTimeImmutable('2026-01-01 12:00:00 UTC'), $this->clock()->now());

        $this->travel(16)->minutes();
        self::assertEquals(new DateTimeImmutable('2026-01-01 12:16:00 UTC'), $this->clock()->now());
    }

    public function testItAlwaysAnswersInUtcWhateverTheAppTimezone(): void
    {
        config(['app.timezone' => 'Europe/Bucharest']);
        date_default_timezone_set('Europe/Bucharest');

        try {
            $this->travelTo(CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC'));

            $now = $this->clock()->now();

            self::assertSame('UTC', $now->getTimezone()->getName());
            self::assertSame('2026-07-01 12:00:00', $now->format('Y-m-d H:i:s'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function testItReturnsAPlainImmutableDateNotACarbonInstance(): void
    {
        // The Application layer must not depend on Carbon.
        self::assertSame(DateTimeImmutable::class, $this->clock()->now()::class);
    }
}
