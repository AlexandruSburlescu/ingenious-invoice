<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\DeliveryOutcome;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertSame(
            ['invoice_id' => $invoice->id()->value, 'outcome' => 'marked-sent-to-client'],
            $this->logger->records[0]['context'],
        );
        self::assertSame(1, $this->transactions->started);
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

    #[DataProvider('referencesWeNeverIssued')]
    public function testAReferenceWeCouldNeverHaveIssuedIsAcknowledgedNotThrown(string $reference): void
    {
        // Their webhook route accepts any UUID-shaped string, including the nil UUID.
        // Throwing here would mean a 500 and a provider retrying forever.
        self::assertSame(DeliveryOutcome::UnknownInvoice, $this->deliver($reference));
        self::assertSame(0, $this->transactions->started);
        self::assertSame(['info'], $this->logger->levels());
        self::assertSame(['invoice_id' => $reference, 'outcome' => 'unknown-invoice'], $this->logger->records[0]['context']);
    }

    /** @return iterable<string, array{string}> */
    public static function referencesWeNeverIssued(): iterable
    {
        yield 'nil uuid' => ['00000000-0000-0000-0000-000000000000'];
        yield 'not a uuid' => ['not-a-uuid'];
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
