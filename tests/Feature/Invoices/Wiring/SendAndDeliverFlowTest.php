<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Wiring;

use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use LogicException;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;
use Modules\Notifications\Infrastructure\Drivers\DriverInterface;
use Ramsey\Uuid\Uuid;
use Tests\Support\Invoices\InvoiceMother;
use Tests\Support\Invoices\SpyNotificationDriver;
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

    private function spyDriver(): SpyNotificationDriver
    {
        $driver = new SpyNotificationDriver;
        $this->app->instance(DriverInterface::class, $driver);

        return $driver;
    }

    private function send(Invoice $invoice): InvoiceView
    {
        return $this->app->make(SendInvoiceHandler::class)->handle(new SendInvoiceCommand($invoice->id()->value))->invoice;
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

    public function testTheInvoiceReachesTheRealNotificationsFacadeAndDriver(): void
    {
        $driver = $this->spyDriver();
        $invoice = $this->stored(InvoiceMother::draft([['Widget', 2, 1500]]));

        $this->send($invoice);

        self::assertCount(1, $driver->sent);
        self::assertSame($invoice->id()->value, $driver->sent[0]['reference']);
        self::assertSame('jane@example.com', $driver->sent[0]['toEmail']);
        self::assertSame("Invoice {$invoice->id()}", $driver->sent[0]['subject']);
        self::assertStringContainsString('Total: 3000', $driver->sent[0]['message']);
    }

    public function testAProviderThatConfirmsDuringTheSendStillEndsInSentToClient(): void
    {
        $driver = $this->spyDriver();
        $driver->afterSend = fn (string $reference) => $this->app['events']->dispatch(
            new WebhookDeliveredEvent(Uuid::fromString($reference)),
        );
        $invoice = $this->stored(InvoiceMother::draft());

        $view = $this->send($invoice);

        self::assertSame('sent-to-client', $view->status);
        self::assertSame(StatusEnum::SentToClient, $this->statusOf($invoice));
    }

    public function testSendingTwiceThroughTheRealWiringEmailsOnce(): void
    {
        $driver = $this->spyDriver();
        $invoice = $this->stored(InvoiceMother::draft());
        $this->send($invoice);

        $again = $this->send($invoice);

        self::assertSame('sending', $again->status);
        self::assertCount(1, $driver->sent);
    }

    public function testWebhookOutcomesAreLoggedAtTheRightLevel(): void
    {
        $draft = $this->stored(InvoiceMother::draft());
        Log::spy();

        $this->webhook($draft->id()->value)->assertNoContent();
        $this->webhook(InvoiceId::generate()->value)->assertNoContent();

        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['invoice_id'] === $draft->id()->value
                && $context['outcome'] === 'not-sending',
        );
        Log::shouldHaveReceived('info')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['outcome'] === 'unknown-invoice',
        );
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

            public function findIdsStuckInSending(DateTimeImmutable $lastAttemptBefore, int $limit): array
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
