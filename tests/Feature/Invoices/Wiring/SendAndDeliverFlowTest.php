<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Wiring;

use Illuminate\Testing\TestResponse;
use LogicException;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Tests\Support\Invoices\InvoiceMother;
use Tests\TestCase;

/**
 * Everything real: our handlers, the Eloquent repository, their Notifications
 * module with its DummyDriver, and their webhook route. Nothing is faked.
 */
final class SendAndDeliverFlowTest extends TestCase
{
    private InvoiceRepositoryInterface $invoices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoices = $this->app->make(InvoiceRepositoryInterface::class);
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

    private function webhook(string $reference): TestResponse
    {
        return $this->getJson("/api/notification/hook/delivered/{$reference}");
    }

    public function testSendThenWebhookEndsInSentToClient(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->app->make(SendInvoiceHandler::class)->handle(new SendInvoiceCommand($invoice->id()->value));
        self::assertSame(StatusEnum::Sending, $this->statusOf($invoice));

        $this->webhook($invoice->id()->value)->assertNoContent();

        self::assertSame(StatusEnum::SentToClient, $this->statusOf($invoice));
    }

    public function testDuplicateWebhooksAreAcknowledged(): void
    {
        $invoice = $this->stored(InvoiceMother::sending());

        $this->webhook($invoice->id()->value)->assertNoContent();
        $this->webhook($invoice->id()->value)->assertNoContent();

        self::assertSame(StatusEnum::SentToClient, $this->statusOf($invoice));
    }

    public function testWebhookForADraftIsAcknowledgedAndChangesNothing(): void
    {
        $invoice = $this->stored(InvoiceMother::draft());

        $this->webhook($invoice->id()->value)->assertNoContent();

        self::assertSame(StatusEnum::Draft, $this->statusOf($invoice));
    }

    public function testWebhookForAnUnknownOrNilReferenceIsAcknowledged(): void
    {
        $this->webhook(InvoiceId::generate()->value)->assertNoContent();
        $this->webhook('00000000-0000-0000-0000-000000000000')->assertNoContent();
    }

    public function testWebhookForAnUppercaseReferenceStillMatches(): void
    {
        $invoice = $this->stored(InvoiceMother::sending());

        $this->webhook(strtoupper($invoice->id()->value))->assertNoContent();

        self::assertSame(StatusEnum::SentToClient, $this->statusOf($invoice));
    }

    public function testADatabaseFailureAnswersAnErrorSoTheProviderRetries(): void
    {
        $invoice = $this->stored(InvoiceMother::sending());
        $working = $this->invoices;
        $this->app->instance(InvoiceRepositoryInterface::class, new class implements InvoiceRepositoryInterface
        {
            public function find(InvoiceId $id): ?Invoice
            {
                throw new LogicException('Database unavailable.');
            }

            public function findForUpdate(InvoiceId $id): ?Invoice
            {
                throw new LogicException('Database unavailable.');
            }

            public function save(Invoice $invoice): void
            {
                throw new LogicException('Database unavailable.');
            }
        });

        $this->webhook($invoice->id()->value)->assertServerError();

        // The provider's retry, once the database is back, completes the delivery.
        $this->app->instance(InvoiceRepositoryInterface::class, $working);
        $this->webhook($invoice->id()->value)->assertNoContent();
        self::assertSame(StatusEnum::SentToClient, $working->find($invoice->id())->status());
    }
}
