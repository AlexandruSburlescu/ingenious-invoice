<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Queries\GetInvoiceHandler;
use Modules\Invoices\Application\Queries\GetInvoiceQuery;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Invoices\InvoiceMother;

final class GetInvoiceHandlerTest extends HandlerTestCase
{
    public function testReturnsTheInvoiceView(): void
    {
        $invoice = InvoiceMother::draft([['Widget', 2, 1500]]);
        $this->invoices->save($invoice);

        $view = (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery($invoice->id()->value));

        self::assertSame($invoice->id()->value, $view->id);
        self::assertSame('draft', $view->status);
        self::assertSame('Jane Doe', $view->customerName);
        self::assertSame('jane@example.com', $view->customerEmail);
        self::assertSame('Widget', $view->productLines[0]->name);
        self::assertSame(2, $view->productLines[0]->quantity);
        self::assertSame(1500, $view->productLines[0]->unitPrice);
        self::assertSame(3000, $view->productLines[0]->totalUnitPrice);
        self::assertSame(3000, $view->totalPrice);
    }

    public function testReadingTakesNoLockAndWritesNothing(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);
        $saves = $this->invoices->saves;

        (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery($invoice->id()->value));

        self::assertSame([], $this->invoices->lockedIds);
        self::assertSame($saves, $this->invoices->saves);
        self::assertSame(0, $this->transactions->started);
    }

    public function testUppercaseIdFindsTheSameInvoice(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);

        $view = (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery(strtoupper($invoice->id()->value)));

        self::assertSame($invoice->id()->value, $view->id);
    }

    #[DataProvider('invoicesInEveryStatus')]
    public function testViewShowsTheCurrentStatus(Invoice $invoice, string $expected): void
    {
        $this->invoices->save($invoice);

        $view = (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery($invoice->id()->value));

        self::assertSame($expected, $view->status);
    }

    /** @return iterable<string, array{Invoice, string}> */
    public static function invoicesInEveryStatus(): iterable
    {
        yield 'draft' => [InvoiceMother::draft(), 'draft'];
        yield 'sending' => [InvoiceMother::sending(), 'sending'];
        yield 'sent-to-client' => [InvoiceMother::sentToClient(), 'sent-to-client'];
    }

    public function testMalformedIdIsRejected(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery('not-a-uuid'));
    }

    public function testUnknownInvoiceIsNotFound(): void
    {
        $this->expectException(InvoiceNotFound::class);

        (new GetInvoiceHandler($this->invoices))->handle(new GetInvoiceQuery(InvoiceId::generate()->value));
    }
}
