<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use LogicException;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * Stores copies, like a database would, so a change that is never saved is never seen.
 * Refuses findForUpdate() outside a transaction, like a real row lock would be pointless.
 */
final class InMemoryInvoiceRepository implements InvoiceRepositoryInterface
{
    /** @var array<string, Invoice> */
    private array $invoices = [];

    public int $saves = 0;

    /** @var list<string> */
    public array $lockedIds = [];

    public function __construct(
        private readonly ?InMemoryTransactionManager $transactions = null,
    ) {}

    public function find(InvoiceId $id): ?Invoice
    {
        return isset($this->invoices[$id->value]) ? clone $this->invoices[$id->value] : null;
    }

    public function findForUpdate(InvoiceId $id): ?Invoice
    {
        if ($this->transactions !== null && ! $this->transactions->inTransaction()) {
            throw new LogicException('findForUpdate() called outside a transaction.');
        }

        $this->lockedIds[] = $id->value;

        return $this->find($id);
    }

    public function save(Invoice $invoice): void
    {
        $this->saves++;
        $this->invoices[$invoice->id()->value] = clone $invoice;
    }

    public function count(): int
    {
        return count($this->invoices);
    }
}
