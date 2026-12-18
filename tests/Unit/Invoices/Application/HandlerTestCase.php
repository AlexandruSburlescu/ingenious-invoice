<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use PHPUnit\Framework\TestCase;
use Tests\Support\Invoices\ArrayLogger;
use Tests\Support\Invoices\FakeInvoiceNotifier;
use Tests\Support\Invoices\FrozenClock;
use Tests\Support\Invoices\InMemoryInvoiceRepository;
use Tests\Support\Invoices\InMemoryTransactionManager;
use Tests\Support\Invoices\InvoiceMother;

abstract class HandlerTestCase extends TestCase
{
    protected InMemoryTransactionManager $transactions;

    protected InMemoryInvoiceRepository $invoices;

    protected FakeInvoiceNotifier $notifier;

    protected ArrayLogger $logger;

    protected FrozenClock $clock;

    protected function setUp(): void
    {
        $this->transactions = new InMemoryTransactionManager;
        $this->invoices = new InMemoryInvoiceRepository($this->transactions);
        $this->notifier = new FakeInvoiceNotifier($this->transactions);
        $this->logger = new ArrayLogger;
        $this->clock = new FrozenClock(InvoiceMother::at());
    }
}
