<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use RuntimeException;
use Throwable;

/**
 * Behaves like a database transaction: what was saved inside it is undone
 * when the callback throws, so tests cannot pass on writes a real database
 * would have rolled back.
 */
final class InMemoryTransactionManager implements TransactionManagerInterface
{
    private int $depth = 0;

    public int $started = 0;

    public int $rolledBack = 0;

    /** Throw when the Nth transaction (1-based) starts, to simulate the database failing. */
    public ?int $failOnTransaction = null;

    /** @var list<InMemoryInvoiceRepository> */
    private array $resources = [];

    public function enlist(InMemoryInvoiceRepository $repository): void
    {
        $this->resources[] = $repository;
    }

    public function transactional(callable $callback): mixed
    {
        $this->started++;

        if ($this->failOnTransaction === $this->started) {
            throw new RuntimeException('Simulated database failure.');
        }

        $snapshots = array_map(static fn (InMemoryInvoiceRepository $r): array => $r->snapshot(), $this->resources);
        $this->depth++;

        try {
            return $callback();
        } catch (Throwable $exception) {
            foreach ($this->resources as $i => $repository) {
                $repository->restore($snapshots[$i]);
            }
            $this->rolledBack++;

            throw $exception;
        } finally {
            $this->depth--;
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }
}
