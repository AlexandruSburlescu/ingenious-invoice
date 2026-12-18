<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Application\Commands\SendResult;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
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
        return new SendInvoiceHandler($this->invoices, $this->notifier, $this->transactions, $this->clock, $this->logger);
    }

    private function send(Invoice|string $invoice): SendResult
    {
        return $this->handler()->handle(new SendInvoiceCommand($invoice instanceof Invoice ? $invoice->id()->value : $invoice));
    }

    private function stored(Invoice $invoice): Invoice
    {
        $this->invoices->save($invoice);

        return $invoice;
    }

    private function reloaded(Invoice $invoice): Invoice
    {
        return $this->invoices->find($invoice->id());
    }

    private function deliverDuringNotify(): void
    {
        $delivered = new MarkInvoiceDeliveredHandler($this->invoices, $this->transactions, $this->logger);
        $this->notifier->beforeOutcome(fn (Invoice $i) => $delivered->handle(new MarkInvoiceDeliveredCommand($i->id()->value)));
    }

    // ---- happy path --------------------------------------------------------

    public function testSendsADraftAndRecordsTheFirstAttempt(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $result = $this->send($invoice);

        self::assertTrue($result->newlySent);
        self::assertSame('sending', $result->invoice->status);
        self::assertSame([$invoice->id()->value], $this->notifier->sent);
        self::assertSame(1, $this->reloaded($invoice)->sendAttempts());
        self::assertEquals($this->clock->now(), $this->reloaded($invoice)->lastSendAttemptAt());
        self::assertSame(['info'], $this->logger->levels());
        self::assertSame(['invoice_id' => $invoice->id()->value], $this->logger->records[0]['context']);
    }

    public function testStatusIsCommittedBeforeTheNotifierIsCalled(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $seen = null;
        $this->notifier->beforeOutcome(function (Invoice $i) use (&$seen): void {
            $seen = $this->invoices->find($i->id())->status();
        });

        $this->send($invoice);

        self::assertSame(StatusEnum::Sending, $seen);
    }

    public function testNoTransactionIsOpenWhileTheNotifierRuns(): void
    {
        $this->send($this->stored(InvoiceMother::draft()));

        self::assertSame([false], $this->notifier->calledInsideTransaction);
    }

    public function testTheInvoiceIsLockedWhileItsStatusChanges(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->send($invoice);

        self::assertSame([$invoice->id()->value], $this->invoices->lockedIds);
        self::assertSame(1, $this->transactions->started);
    }

    public function testUppercaseIdAddressesTheSameInvoice(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->send(strtoupper($invoice->id()->value));

        self::assertSame(StatusEnum::Sending, $this->reloaded($invoice)->status());
    }

    public function testReturnsTheFreshStateWhenDeliveryIsConfirmedDuringTheCall(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->deliverDuringNotify();

        self::assertSame('sent-to-client', $this->send($invoice)->invoice->status);
    }

    // ---- idempotency: one email, however many calls -------------------------

    #[DataProvider('alreadyStarted')]
    public function testARepeatedSendChangesNothingAndEmailsNobody(Invoice $invoice, string $expectedStatus): void
    {
        $this->stored($invoice);
        $saves = $this->invoices->saves;
        $attempts = $invoice->sendAttempts();

        $result = $this->send($invoice);

        self::assertFalse($result->newlySent);
        self::assertSame($expectedStatus, $result->invoice->status);
        self::assertSame([], $this->notifier->sent);
        self::assertSame($saves, $this->invoices->saves);
        self::assertSame($attempts, $this->reloaded($invoice)->sendAttempts());
        self::assertSame(['info'], $this->logger->levels());
        self::assertSame(['invoice_id' => $invoice->id()->value], $this->logger->records[0]['context']);
    }

    /** @return iterable<string, array{Invoice, string}> */
    public static function alreadyStarted(): iterable
    {
        yield 'sending' => [InvoiceMother::sending(), 'sending'];
        yield 'sent-to-client' => [InvoiceMother::sentToClient(), 'sent-to-client'];
    }

    public function testManyCallsForTheSameInvoiceEmailOnce(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $results = array_map(fn (): SendResult => $this->send($invoice), range(1, 5));

        self::assertCount(1, $this->notifier->sent);
        self::assertSame([true, false, false, false, false], array_map(static fn (SendResult $r): bool => $r->newlySent, $results));
    }

    public function testACallArrivingWhileTheFirstIsTalkingToTheProviderIsANoOp(): void
    {
        // The second request runs while the first is inside notify(): the row is already "sending".
        $invoice = $this->stored(InvoiceMother::draft());
        $second = null;
        $this->notifier->beforeOutcome(function () use ($invoice, &$second): void {
            $this->notifier->beforeOutcome(static fn () => null);
            $second = $this->send($invoice);
        });

        $first = $this->send($invoice);

        self::assertTrue($first->newlySent);
        self::assertFalse($second->newlySent);
        self::assertCount(1, $this->notifier->sent);
    }

    // ---- rejected sends: nobody is emailed ---------------------------------

    public function testUnknownInvoiceIsNotFound(): void
    {
        try {
            $this->send(InvoiceId::generate()->value);
            self::fail('Expected InvoiceNotFound.');
        } catch (InvoiceNotFound) {
            self::assertSame([], $this->notifier->sent);
        }
    }

    public function testMalformedIdIsRejectedBeforeAnyWork(): void
    {
        try {
            $this->send('not-a-uuid');
            self::fail('Expected InvalidInvoiceData.');
        } catch (InvalidInvoiceData) {
            self::assertSame(0, $this->transactions->started);
        }
    }

    public function testDraftWithoutLinesIsNotSent(): void
    {
        $invoice = $this->stored(InvoiceMother::empty());

        try {
            $this->send($invoice);
            self::fail('Expected InvoiceNotReadyToSend.');
        } catch (InvoiceNotReadyToSend) {
            self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());
            self::assertSame([], $this->notifier->sent);
        }
    }

    // ---- provider failures: accepted, retried later -------------------------

    public function testProviderFailureKeepsTheInvoiceSendingForTheRetryJob(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $cause = new RuntimeException('SMTP down');
        $this->notifier->failWith($cause);

        $result = $this->send($invoice);

        self::assertTrue($result->newlySent);
        self::assertSame('sending', $result->invoice->status);
        self::assertSame(1, $this->reloaded($invoice)->sendAttempts());
        self::assertSame(['warning'], $this->logger->levels());
        self::assertSame($invoice->id()->value, $this->logger->records[0]['context']['invoice_id']);
        self::assertSame($cause, $this->logger->records[0]['context']['exception']);
    }

    public function testProviderFailureAfterDeliveryWasConfirmedLeavesItDelivered(): void
    {
        // The provider accepted the email and its webhook landed, then our call timed out.
        $invoice = $this->stored(InvoiceMother::draft());
        $this->deliverDuringNotify();
        $this->notifier->failWith(new RuntimeException('read timeout'));

        $result = $this->send($invoice);

        self::assertSame('sent-to-client', $result->invoice->status);
    }

    // ---- database failures -------------------------------------------------

    public function testFailingToSaveTheStatusEmailsNobodyAndChangesNothing(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->invoices->failNextSaveWith = new RuntimeException('disk full');

        try {
            $this->send($invoice);
            self::fail('Expected the save failure to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('disk full', $exception->getMessage());
            self::assertSame([], $this->notifier->sent);
            self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());
            self::assertSame(1, $this->transactions->rolledBack);
        }
    }

    public function testDatabaseFailureWhileMarkingSendingEmailsNobody(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->transactions->failOnTransaction = 1;

        try {
            $this->send($invoice);
            self::fail('Expected the database failure to propagate.');
        } catch (RuntimeException) {
            self::assertSame([], $this->notifier->sent);
            self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());
        }
    }

    public function testInvoiceRemovedWhileSendingIsReportedNotHidden(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());
        $this->notifier->beforeOutcome(fn (Invoice $i) => $this->invoices->forget($i->id()));

        $this->expectException(InvoiceNotFound::class);

        $this->send($invoice);
    }
}
