<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use PHPUnit\Framework\TestCase;
use Tests\Support\Invoices\ArrayLogger;
use Tests\Support\Invoices\FakeInvoiceNotifier;
use Tests\Support\Invoices\InMemoryInvoiceRepository;
use Tests\Support\Invoices\InMemoryTransactionManager;

abstract class HandlerTestCase extends TestCase
{
    protected InMemoryTransactionManager $transactions;

    protected InMemoryInvoiceRepository $invoices;

    protected FakeInvoiceNotifier $notifier;

    protected ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->transactions = new InMemoryTransactionManager;
        $this->invoices = new InMemoryInvoiceRepository($this->transactions);
        $this->notifier = new FakeInvoiceNotifier($this->transactions);
        $this->logger = new ArrayLogger;
    }
}
