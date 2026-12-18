<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use LogicException;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Throwable;

/**
 * Stores copies, like a database would, so a change that is never saved is never seen.
 * Refuses findForUpdate() outside a transaction: a lock there would protect nothing.
 */
final class InMemoryInvoiceRepository implements InvoiceRepositoryInterface
{
    /** @var array<string, Invoice> */
    private array $invoices = [];

    public int $saves = 0;

    public int $reads = 0;

    /** @var list<string> */
    public array $lockedIds = [];

    /** Make the next save() throw, to simulate a write failing mid-transaction. */
    public ?Throwable $failNextSaveWith = null;

    public function __construct(
        private readonly ?InMemoryTransactionManager $transactions = null,
    ) {
        $this->transactions?->enlist($this);
    }

    public function find(InvoiceId $id): ?Invoice
    {
        $this->reads++;

        return isset($this->invoices[$id->value]) ? clone $this->invoices[$id->value] : null;
    }

    public function findForUpdate(InvoiceId $id): ?Invoice
    {
        if ($this->transactions !== null && ! $this->transactions->inTransaction()) {
            throw new LogicException('findForUpdate() called outside a transaction.');
        }

        $this->lockedIds[] = $id->value;

        return isset($this->invoices[$id->value]) ? clone $this->invoices[$id->value] : null;
    }

    public function save(Invoice $invoice): void
    {
        if ($this->failNextSaveWith !== null) {
            $exception = $this->failNextSaveWith;
            $this->failNextSaveWith = null;

            throw $exception;
        }

        $this->saves++;
        $this->invoices[$invoice->id()->value] = clone $invoice;
    }

    public function forget(InvoiceId $id): void
    {
        unset($this->invoices[$id->value]);
    }

    public function count(): int
    {
        return count($this->invoices);
    }

    /** @return array<string, Invoice> */
    public function snapshot(): array
    {
        return array_map(static fn (Invoice $i): Invoice => clone $i, $this->invoices);
    }

    /** @param array<string, Invoice> $snapshot */
    public function restore(array $snapshot): void
    {
        $this->invoices = $snapshot;
    }
}
