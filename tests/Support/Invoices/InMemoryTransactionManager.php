<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Modules\Invoices\Application\Ports\TransactionManagerInterface;

final class InMemoryTransactionManager implements TransactionManagerInterface
{
    private int $depth = 0;

    public int $started = 0;

    /** Throw from the Nth transaction (1-based) to simulate the database failing. */
    public ?int $failOnTransaction = null;

    public function transactional(callable $callback): mixed
    {
        $this->started++;

        if ($this->failOnTransaction === $this->started) {
            throw new \RuntimeException('Simulated database failure.');
        }

        $this->depth++;

        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }
}
