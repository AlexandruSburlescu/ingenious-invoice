<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;

final class SendInvoiceHandlerTest extends HandlerTestCase
{
    private function handler(): SendInvoiceHandler
    {
        return new SendInvoiceHandler($this->invoices, $this->notifier, $this->transactions, $this->logger);
    }

    private function stored(Invoice $invoice): Invoice
    {
        $this->invoices->save($invoice);

        return $invoice;
    }

    private function statusOf(Invoice $invoice): StatusEnum
    {
        return $this->invoices->find($invoice->id())->status();
    }

    // ---- happy path --------------------------------------------------------

    public function testSendsADraftAndMovesItToSending(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $view = $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertSame('sending', $view->status);
        self::assertSame($invoice->id()->value, $view->id);
        self::assertSame(StatusEnum::Sending, $this->statusOf($invoice));
        self::assertSame([$invoice->id()->value], $this->notifier->sent);
        self::assertSame(['info'], $this->logger->levels());
        self::assertSame($invoice->id()->value, $this->logger->records[0]['context']['invoice_id']);
    }

    public function testStatusIsCommittedBeforeTheNotifierIsCalled(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $statusSeenByNotifier = null;
        $this->notifier->beforeOutcome(function (Invoice $i) use (&$statusSeenByNotifier): void {
            $statusSeenByNotifier = $this->invoices->find($i->id())->status();
        });

        $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertSame(StatusEnum::Sending, $statusSeenByNotifier);
    }

    public function testNoTransactionIsOpenWhileTheNotifierRuns(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertSame([false], $this->notifier->calledInsideTransaction);
    }

    public function testTheInvoiceIsLockedWhileItsStatusChanges(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertSame([$invoice->id()->value], $this->invoices->lockedIds);
        self::assertSame(1, $this->transactions->started);
    }

    public function testUppercaseIdAddressesTheSameInvoice(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->handler()->handle(new SendInvoiceCommand(strtoupper($invoice->id()->value)));

        self::assertSame(StatusEnum::Sending, $this->statusOf($invoice));
    }

    public function testReturnsTheFreshStateWhenDeliveryIsConfirmedDuringTheCall(): void
    {
        // The mock provider fires its webhook synchronously, inside notify().
        $invoice = $this->stored(InvoiceMother::draft());
        $delivered = new MarkInvoiceDeliveredHandler($this->invoices, $this->transactions, $this->logger);
        $this->notifier->beforeOutcome(fn (Invoice $i) => $delivered->handle(new MarkInvoiceDeliveredCommand($i->id()->value)));

        $view = $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertSame('sent-to-client', $view->status);
    }

    // ---- rejected sends: nobody is emailed ---------------------------------

    public function testUnknownInvoiceIsNotFound(): void
    {
        try {
            $this->handler()->handle(new SendInvoiceCommand(InvoiceId::generate()->value));
            self::fail('Expected InvoiceNotFound.');
        } catch (InvoiceNotFound) {
            self::assertSame([], $this->notifier->sent);
        }
    }

    public function testMalformedIdIsRejectedBeforeAnyWork(): void
    {
        try {
            $this->handler()->handle(new SendInvoiceCommand('not-a-uuid'));
            self::fail('Expected InvalidInvoiceData.');
        } catch (InvalidInvoiceData) {
            self::assertSame(0, $this->transactions->started);
            self::assertSame([], $this->notifier->sent);
        }
    }

    #[DataProvider('nonDraftInvoices')]
    public function testOnlyDraftsCanBeSent(Invoice $invoice): void
    {
        $this->stored($invoice);
        $before = $invoice->status();

        try {
            $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
            self::fail('Expected InvalidStatusTransition.');
        } catch (InvalidStatusTransition) {
            self::assertSame($before, $this->statusOf($invoice));
            self::assertSame([], $this->notifier->sent);
        }
    }

    /** @return iterable<string, array{Invoice}> */
    public static function nonDraftInvoices(): iterable
    {
        yield 'sending' => [InvoiceMother::sending()];
        yield 'sent-to-client' => [InvoiceMother::sentToClient()];
    }

    public function testDraftWithoutLinesIsNotSent(): void
    {
        $invoice = $this->stored(InvoiceMother::empty());

        try {
            $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
            self::fail('Expected InvoiceNotReadyToSend.');
        } catch (InvoiceNotReadyToSend) {
            self::assertSame(StatusEnum::Draft, $this->statusOf($invoice));
            self::assertSame([], $this->notifier->sent);
        }
    }

    public function testSecondSendOfTheSameInvoiceIsRejectedAndEmailsOnlyOnce(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));

        try {
            $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
            self::fail('Expected InvalidStatusTransition.');
        } catch (InvalidStatusTransition) {
            self::assertCount(1, $this->notifier->sent);
        }
    }

    public function testFailingToSaveTheStatusEmailsNobodyAndChangesNothing(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->invoices->failNextSaveWith = new RuntimeException('disk full');

        try {
            $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
            self::fail('Expected the save failure to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('disk full', $exception->getMessage());
            self::assertSame([], $this->notifier->sent);
            self::assertSame(StatusEnum::Draft, $this->statusOf($invoice));
            self::assertSame(1, $this->transactions->rolledBack);
        }
    }

    public function testInvoiceRemovedWhileSendingIsReportedNotHidden(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->notifier->beforeOutcome(fn (Invoice $i) => $this->invoices->forget($i->id()));

        $this->expectException(InvoiceNotFound::class);

        $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
    }

    public function testDatabaseFailureWhileMarkingSendingEmailsNobody(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->transactions->failOnTransaction = 1;

        try {
            $this->handler()->handle(new SendInvoiceCommand($invoice->id()->value));
            self::fail('Expected the database failure to propagate.');
        } catch (RuntimeException) {
            self::assertSame([], $this->notifier->sent);
            self::assertSame(StatusEnum::Draft, $this->statusOf($invoice));
        }
    }
}
