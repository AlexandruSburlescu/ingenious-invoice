<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use LogicException;
use Modules\Invoices\Domain\Enums\StatusEnum;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;

/**
 * The handler tests are only as honest as their fakes: these pin the fakes to
 * how a real database behaves.
 */
final class InMemoryFakesTest extends HandlerTestCase
{
    public function testWritesInsideAFailedTransactionAreRolledBack(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);

        try {
            $this->transactions->transactional(function () use ($invoice): void {
                $locked = $this->invoices->findForUpdate($invoice->id());
                $locked->markSending(InvoiceMother::at());
                $this->invoices->save($locked);
                $this->invoices->save(InvoiceMother::draft());

                throw new RuntimeException('boom');
            });
            self::fail('Expected the exception to propagate.');
        } catch (RuntimeException) {
            self::assertSame(StatusEnum::Draft, $this->invoices->find($invoice->id())->status());
            self::assertSame(1, $this->invoices->count());
            self::assertSame(1, $this->transactions->rolledBack);
        }
    }

    public function testWritesInsideASuccessfulTransactionAreKept(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);

        $this->transactions->transactional(function () use ($invoice): void {
            $locked = $this->invoices->findForUpdate($invoice->id());
            $locked->markSending(InvoiceMother::at());
            $this->invoices->save($locked);
        });

        self::assertSame(StatusEnum::Sending, $this->invoices->find($invoice->id())->status());
        self::assertSame(0, $this->transactions->rolledBack);
    }

    public function testUnsavedChangesAreNotVisible(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);

        $invoice->markSending(InvoiceMother::at());

        self::assertSame(StatusEnum::Draft, $this->invoices->find($invoice->id())->status());
    }

    public function testLockingOutsideATransactionIsRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->invoices->findForUpdate(InvoiceMother::draft()->id());
    }
}
