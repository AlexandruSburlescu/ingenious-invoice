<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Closure;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Entities\Invoice;
use Throwable;

final class FakeInvoiceNotifier implements InvoiceNotifierInterface
{
    /** @var list<string> invoice ids, in call order */
    public array $sent = [];

    /** @var list<bool> whether a transaction was open at each call */
    public array $calledInsideTransaction = [];

    private ?Throwable $failWith = null;

    private ?Closure $before = null;

    public function __construct(
        private readonly ?InMemoryTransactionManager $transactions = null,
    ) {}

    public function failWith(Throwable $exception): self
    {
        $this->failWith = $exception;

        return $this;
    }

    public function succeed(): self
    {
        $this->failWith = null;

        return $this;
    }

    /**
     * Runs before the outcome, e.g. to simulate a delivery webhook racing the call.
     */
    public function beforeOutcome(Closure $callback): self
    {
        $this->before = $callback;

        return $this;
    }

    public function notifyInvoiceSent(Invoice $invoice): void
    {
        $this->sent[] = $invoice->id()->value;
        $this->calledInsideTransaction[] = $this->transactions?->inTransaction() ?? false;

        if ($this->before !== null) {
            ($this->before)($invoice);
        }

        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
