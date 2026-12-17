<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Invoices\InvoiceMother;

final class InvoiceTest extends TestCase
{
    // ---- creation & totals -------------------------------------------------

    public function testNewInvoiceIsAlwaysADraft(): void
    {
        $invoice = InvoiceMother::draft();

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    public function testInvoiceCanBeCreatedWithoutProductLines(): void
    {
        $invoice = InvoiceMother::empty();

        self::assertSame([], $invoice->productLines());
        self::assertSame(0, $invoice->totalPrice());
        self::assertFalse($invoice->hasSendableProductLines());
    }

    public function testTotalPriceIsTheSumOfLineTotals(): void
    {
        $invoice = InvoiceMother::draft([['A', 2, 1500], ['B', 1, 999], ['C', 10, 1]]);

        self::assertSame(3000 + 999 + 10, $invoice->totalPrice());
    }

    public function testProductLinesKeepTheirOrderAndAreReindexed(): void
    {
        $lines = [3 => ProductLine::create('First', 1, 1), 7 => ProductLine::create('Second', 1, 1)];

        $invoice = Invoice::create(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), $lines);

        self::assertSame([0, 1], array_keys($invoice->productLines()));
        self::assertSame(['First', 'Second'], array_map(static fn (ProductLine $l): string => $l->name, $invoice->productLines()));
    }

    public function testTotalThatWouldOverflowAnIntegerIsRejectedUpFront(): void
    {
        $max = ProductLine::create('Max', Quantity::MAX, UnitPrice::MAX);

        $this->expectException(InvalidInvoiceData::class);

        // Three max lines exceed PHP_INT_MAX; PHP would silently produce a float.
        Invoice::create(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), [$max, $max, $max]);
    }

    public function testTotalJustBelowOverflowIsAccepted(): void
    {
        $max = ProductLine::create('Max', Quantity::MAX, UnitPrice::MAX);

        $invoice = Invoice::create(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), [$max, $max]);

        self::assertSame(2 * Quantity::MAX * UnitPrice::MAX, $invoice->totalPrice());
    }

    public function testReconstituteKeepsStoredState(): void
    {
        $id = InvoiceId::generate();
        $line = ProductLine::create('A', 1, 5);

        $invoice = Invoice::reconstitute($id, new CustomerName('X'), new CustomerEmail('x@example.com'), StatusEnum::Sending, [$line]);

        self::assertTrue($id->equals($invoice->id()));
        self::assertSame(StatusEnum::Sending, $invoice->status());
        self::assertSame('X', $invoice->customerName()->value);
        self::assertSame('x@example.com', $invoice->customerEmail()->value);
        self::assertSame([$line], $invoice->productLines());
    }

    // ---- draft -> sending --------------------------------------------------

    public function testDraftWithLinesCanBeMarkedSending(): void
    {
        $invoice = InvoiceMother::draft();

        $invoice->markSending();

        self::assertSame(StatusEnum::Sending, $invoice->status());
    }

    public function testDraftWithoutLinesCannotBeSentAndStaysDraft(): void
    {
        $invoice = InvoiceMother::empty();

        try {
            $invoice->markSending();
            self::fail('Expected InvoiceNotReadyToSend.');
        } catch (InvoiceNotReadyToSend) {
            self::assertSame(StatusEnum::Draft, $invoice->status());
        }
    }

    #[DataProvider('nonDraftInvoices')]
    public function testOnlyADraftCanBeMarkedSending(Invoice $invoice): void
    {
        $before = $invoice->status();

        try {
            $invoice->markSending();
            self::fail('Expected InvalidStatusTransition.');
        } catch (InvalidStatusTransition) {
            self::assertSame($before, $invoice->status());
        }
    }

    /** @return iterable<string, array{Invoice}> */
    public static function nonDraftInvoices(): iterable
    {
        yield 'sending' => [InvoiceMother::sending()];
        yield 'sent-to-client' => [InvoiceMother::sentToClient()];
    }

    // ---- sending -> sent-to-client -----------------------------------------

    public function testSendingInvoiceCanBeMarkedSentToClient(): void
    {
        $invoice = InvoiceMother::sending();

        $invoice->markSentToClient();

        self::assertSame(StatusEnum::SentToClient, $invoice->status());
    }

    #[DataProvider('nonSendingInvoices')]
    public function testOnlyASendingInvoiceCanBeMarkedSentToClient(Invoice $invoice): void
    {
        $before = $invoice->status();

        try {
            $invoice->markSentToClient();
            self::fail('Expected InvalidStatusTransition.');
        } catch (InvalidStatusTransition) {
            self::assertSame($before, $invoice->status());
        }
    }

    /** @return iterable<string, array{Invoice}> */
    public static function nonSendingInvoices(): iterable
    {
        yield 'draft' => [InvoiceMother::draft()];
        yield 'sent-to-client' => [InvoiceMother::sentToClient()];
    }

    public function testSentToClientIsTerminal(): void
    {
        $invoice = InvoiceMother::sentToClient();

        foreach ([
            fn () => $invoice->markSending(),
            fn () => $invoice->markSentToClient(),
        ] as $transition) {
            try {
                $transition();
                self::fail('Expected InvalidStatusTransition.');
            } catch (InvalidStatusTransition) {
                self::assertSame(StatusEnum::SentToClient, $invoice->status());
            }
        }
    }

    public function testStatusOutsideTheReadmeCannotBeLoaded(): void
    {
        $this->expectException(\ValueError::class);

        StatusEnum::from('paid');
    }

    public function testTheOnlyStatusesAreTheOnesInTheReadme(): void
    {
        self::assertSame(
            ['draft', 'sending', 'sent-to-client'],
            array_map(static fn (StatusEnum $s): string => $s->value, StatusEnum::cases()),
        );
    }

    // ---- guarding the aggregate ------------------------------------------

    /**
     * @param  list<mixed>  $lines
     */
    #[DataProvider('notProductLines')]
    public function testOnlyProductLinesAreAccepted(array $lines): void
    {
        $this->expectException(InvalidInvoiceData::class);
        $this->expectExceptionMessage('Expected a ProductLine');

        Invoice::create(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), $lines);
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function notProductLines(): iterable
    {
        yield 'array' => [[['name' => 'Widget', 'quantity' => 1, 'unit_price' => 1]]];
        yield 'string' => [['Widget']];
        yield 'null' => [[null]];
        yield 'other object' => [[new \stdClass]];
        yield 'mixed with a valid line' => [[ProductLine::create('Widget', 1, 1), 'oops']];
    }

    public function testAStoredTotalBeyondTheIntegerRangeFailsToLoad(): void
    {
        $max = ProductLine::create('Max', Quantity::MAX, UnitPrice::MAX);

        $this->expectException(InvalidInvoiceData::class);

        Invoice::reconstitute(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), StatusEnum::Draft, [$max, $max, $max]);
    }

    #[DataProvider('nonDraftStatuses')]
    public function testANonDraftInvoiceWithoutLinesFailsToLoad(StatusEnum $status): void
    {
        $this->expectException(InvalidInvoiceData::class);
        $this->expectExceptionMessage('has no product lines');

        Invoice::reconstitute(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), $status, []);
    }

    /** @return iterable<string, array{StatusEnum}> */
    public static function nonDraftStatuses(): iterable
    {
        yield 'sending' => [StatusEnum::Sending];
        yield 'sent-to-client' => [StatusEnum::SentToClient];
    }

    public function testAnEmptyDraftLoadsFine(): void
    {
        $invoice = Invoice::reconstitute(InvoiceId::generate(), new CustomerName('X'), new CustomerEmail('x@example.com'), StatusEnum::Draft, []);

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    public function testChangingTheReturnedLinesDoesNotChangeTheInvoice(): void
    {
        $invoice = InvoiceMother::draft([['A', 1, 100]]);

        $lines = $invoice->productLines();
        $lines[] = ProductLine::create('Injected', 1, 1_000_000);
        unset($lines[0]);

        self::assertCount(1, $invoice->productLines());
        self::assertSame('A', $invoice->productLines()[0]->name);
        self::assertSame(100, $invoice->totalPrice());
    }

    public function testNotReadyToSendErrorNamesTheInvoice(): void
    {
        $invoice = InvoiceMother::empty();

        $this->expectException(InvoiceNotReadyToSend::class);
        $this->expectExceptionMessage((string) $invoice->id());

        $invoice->markSending();
    }

    public function testCustomerDetailsAreExposedAsGiven(): void
    {
        $invoice = InvoiceMother::draft();

        self::assertSame('Jane Doe', $invoice->customerName()->value);
        self::assertSame('jane@example.com', $invoice->customerEmail()->value);
    }

    public function testTransitionErrorNamesBothStatuses(): void
    {
        $this->expectExceptionMessageMatches('/from \[sent-to-client\] to \[sending\]/');

        InvoiceMother::sentToClient()->markSending();
    }
}
