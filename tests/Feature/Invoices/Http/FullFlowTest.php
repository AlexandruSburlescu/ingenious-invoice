<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

/**
 * The README's whole story, through HTTP only: create -> send -> delivered webhook -> view.
 */
final class FullFlowTest extends InvoiceFeatureTestCase
{
    public function testCreateSendDeliverView(): void
    {
        $id = $this->createInvoice();
        self::assertSame('draft', $this->statusOf($id));

        $this->sendInvoice($id)->assertAccepted()->assertJsonPath('data.status', 'sending');
        self::assertSame('sending', $this->statusOf($id));

        $this->deliveryWebhook($id)->assertNoContent();

        $this->getJson("/api/invoices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent-to-client')
            ->assertJsonPath('data.total_price', 3999);
        self::assertCount(1, $this->notifications->sent);
    }

    public function testAnInvoiceCreatedEmptyCanNeverBeSent(): void
    {
        $id = $this->createInvoice(['product_lines' => []]);

        $this->sendInvoice($id)->assertUnprocessable();
        $this->deliveryWebhook($id)->assertNoContent();

        self::assertSame('draft', $this->statusOf($id));
        self::assertSame([], $this->notifications->sent);
    }

    public function testTwoInvoicesDoNotAffectEachOther(): void
    {
        $a = $this->createInvoice();
        $b = $this->createInvoice();

        $this->sendInvoice($a)->assertAccepted();
        $this->deliveryWebhook($a)->assertNoContent();

        self::assertSame('sent-to-client', $this->statusOf($a));
        self::assertSame('draft', $this->statusOf($b));
    }
}
