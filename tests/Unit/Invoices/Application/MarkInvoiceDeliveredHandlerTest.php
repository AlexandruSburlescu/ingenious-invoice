<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\DeliveryOutcome;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;

final class MarkInvoiceDeliveredHandlerTest extends HandlerTestCase
{
    private function deliver(string $id): DeliveryOutcome
    {
        return (new MarkInvoiceDeliveredHandler($this->invoices, $this->transactions, $this->logger))
            ->handle(new MarkInvoiceDeliveredCommand($id));
    }

    public function testSendingInvoiceBecomesSentToClient(): void
    {
        $invoice = InvoiceMother::sending();
        $this->invoices->save($invoice);

        self::assertSame(DeliveryOutcome::MarkedSentToClient, $this->deliver($invoice->id()->value));
        self::assertSame(StatusEnum::SentToClient, $this->invoices->find($invoice->id())->status());
        self::assertSame([$invoice->id()->value], $this->invoices->lockedIds);
        self::assertSame(['info'], $this->logger->levels());
    }

    public function testReplayedConfirmationsAreIdempotent(): void
    {
        $invoice = InvoiceMother::sending();
        $this->invoices->save($invoice);
        $this->deliver($invoice->id()->value);
        $savesAfterFirst = $this->invoices->saves;

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(DeliveryOutcome::AlreadySentToClient, $this->deliver($invoice->id()->value));
        }

        self::assertSame(StatusEnum::SentToClient, $this->invoices->find($invoice->id())->status());
        self::assertSame($savesAfterFirst, $this->invoices->saves);
        self::assertFalse($this->logger->hasLevel('warning'));
    }

    public function testConfirmationForADraftIsIgnoredWithAWarning(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);
        $saves = $this->invoices->saves;

        self::assertSame(DeliveryOutcome::NotSending, $this->deliver($invoice->id()->value));
        self::assertSame(StatusEnum::Draft, $this->invoices->find($invoice->id())->status());
        self::assertSame($saves, $this->invoices->saves);
        self::assertSame(['warning'], $this->logger->levels());
        self::assertSame($invoice->id()->value, $this->logger->records[0]['context']['invoice_id']);
    }

    public function testConfirmationForAnUnknownIdIsIgnoredQuietly(): void
    {
        self::assertSame(DeliveryOutcome::UnknownInvoice, $this->deliver(InvoiceId::generate()->value));
        self::assertSame(0, $this->invoices->saves);
        self::assertSame(['info'], $this->logger->levels());
    }

    public function testUppercaseReferenceFindsTheInvoice(): void
    {
        $invoice = InvoiceMother::sending();
        $this->invoices->save($invoice);

        self::assertSame(DeliveryOutcome::MarkedSentToClient, $this->deliver(strtoupper($invoice->id()->value)));
    }

    public function testDatabaseFailurePropagatesSoTheProviderRetries(): void
    {
        $invoice = InvoiceMother::sending();
        $this->invoices->save($invoice);
        $this->transactions->failOnTransaction = 1;

        try {
            $this->deliver($invoice->id()->value);
            self::fail('Expected the database failure to propagate.');
        } catch (RuntimeException) {
            self::assertSame(StatusEnum::Sending, $this->invoices->find($invoice->id())->status());
        }

        // The provider's retry then succeeds.
        $this->transactions->failOnTransaction = null;
        self::assertSame(DeliveryOutcome::MarkedSentToClient, $this->deliver($invoice->id()->value));
    }
}
