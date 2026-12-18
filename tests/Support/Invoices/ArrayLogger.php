<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Psr\Log\AbstractLogger;
use Stringable;

final class ArrayLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    public function hasLevel(string $level): bool
    {
        return array_any($this->records, static fn (array $r): bool => $r['level'] === $level);
    }

    /** @return list<string> */
    public function levels(): array
    {
        return array_map(static fn (array $r): string => $r['level'], $this->records);
    }
}
