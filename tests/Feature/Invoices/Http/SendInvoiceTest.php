<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Modules\Notifications\Api\Data\NotifyData;
use Ramsey\Uuid\Uuid;

final class SendInvoiceTest extends InvoiceFeatureTestCase
{
    public function testSendingADraftEmailsTheCustomerAndMovesItToSending(): void
    {
        $id = $this->createInvoice();

        $this->sendInvoice($id)
            ->assertAccepted()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'sending')
            ->assertJsonPath('data.total_price', 3999);

        self::assertSame('sending', $this->statusOf($id));

        self::assertCount(1, $this->notifications->sent);
        $notification = $this->notifications->sent[0];
        self::assertInstanceOf(NotifyData::class, $notification);
        self::assertSame($id, $notification->resourceId->toString());
        self::assertSame('jane@example.com', $notification->toEmail);
        self::assertStringContainsString($id, $notification->subject);
        self::assertStringContainsString('3999', $notification->message);
    }

    public function testARequestBodyCannotChangeWhatIsSentOrTheStatus(): void
    {
        $id = $this->createInvoice();

        $this->postJson("/api/invoices/{$id}/send", [
            'status' => 'sent-to-client',
            'customer_email' => 'attacker@example.com',
            'total_price' => 1,
        ])->assertAccepted()->assertJsonPath('data.status', 'sending')->assertJsonPath('data.total_price', 3999);

        self::assertSame('jane@example.com', $this->notifications->sent[0]->toEmail);
        $this->getJson("/api/invoices/{$id}")->assertJsonPath('data.customer_email', 'jane@example.com');
    }

    public function testInvoiceWithoutLinesCannotBeSent(): void
    {
        $id = $this->createInvoice(['product_lines' => []]);

        $this->sendInvoice($id)->assertUnprocessable()->assertJsonStructure(['message']);

        self::assertSame('draft', $this->statusOf($id));
        self::assertSame([], $this->notifications->sent);
    }

    public function testARepeatedSendIsIdempotentAndEmailsOnlyOnce(): void
    {
        $id = $this->createInvoice();

        $this->sendInvoice($id)->assertAccepted();
        $this->sendInvoice($id)->assertOk()->assertJsonPath('data.status', 'sending');
        $this->sendInvoice($id)->assertOk()->assertJsonPath('data.status', 'sending');

        self::assertCount(1, $this->notifications->sent);
        self::assertSame('sending', $this->statusOf($id));
    }

    public function testSendingADeliveredInvoiceAgainChangesNothing(): void
    {
        $id = $this->createInvoice();
        $this->sendInvoice($id)->assertAccepted();
        $this->deliveryWebhook($id)->assertNoContent();

        $this->sendInvoice($id)->assertOk()->assertJsonPath('data.status', 'sent-to-client');

        self::assertCount(1, $this->notifications->sent);
        self::assertSame('sent-to-client', $this->statusOf($id));
    }

    public function testUppercaseIdSendsTheSameInvoice(): void
    {
        $id = $this->createInvoice();

        $this->sendInvoice(strtoupper($id))->assertAccepted()->assertJsonPath('data.id', $id);
    }

    public function testUnknownInvoiceIs404(): void
    {
        $this->sendInvoice(Uuid::uuid4()->toString())->assertNotFound()->assertJsonStructure(['message']);
        $this->sendInvoice('not-a-uuid')->assertNotFound();
        $this->sendInvoice('00000000-0000-0000-0000-000000000000')->assertNotFound();
    }

    public function testSendIsPostOnly(): void
    {
        $id = $this->createInvoice();

        $this->getJson("/api/invoices/{$id}/send")->assertMethodNotAllowed();
        self::assertSame('draft', $this->statusOf($id));
    }
}
