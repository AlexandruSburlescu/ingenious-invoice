<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Closure;
use DateTimeImmutable;
use LogicException;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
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

    /** Runs between listing stuck invoices and returning them, to simulate a race. */
    public ?Closure $afterListingStuck = null;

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

    public function findIdsStuckInSending(DateTimeImmutable $lastAttemptBefore, int $limit): array
    {
        $stuck = array_values(array_filter(
            $this->invoices,
            static fn (Invoice $i): bool => $i->status() === StatusEnum::Sending
                && $i->lastSendAttemptAt() !== null
                && $i->lastSendAttemptAt() < $lastAttemptBefore,
        ));
        usort($stuck, static fn (Invoice $a, Invoice $b): int => $a->lastSendAttemptAt() <=> $b->lastSendAttemptAt());

        $ids = array_map(static fn (Invoice $i): InvoiceId => $i->id(), array_slice($stuck, 0, $limit));

        if ($this->afterListingStuck !== null) {
            ($this->afterListingStuck)();
        }

        return $ids;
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
