<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use RuntimeException;

/**
 * One invoice through every feature at once, the way a real client would hit them:
 * idempotent create, a send while the provider is down, a client retry, the
 * retry job, a late webhook, a duplicate webhook and a stray repeat send.
 */
final class EverythingTogetherTest extends InvoiceFeatureTestCase
{
    public function testTheWholeStory(): void
    {
        $createKey = ['Idempotency-Key' => 'create-order-42'];
        $sendKey = ['Idempotency-Key' => 'send-order-42'];

        // 1. Create; the response is lost on the way back, so the client retries with the same key.
        $id = $this->postJson('/api/invoices', $this->payload(), $createKey)->assertCreated()->json('data.id');
        $this->postJson('/api/invoices', $this->payload(), $createKey)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('invoices', 1);

        // 2. Send while the email provider is down: accepted, owned by the system from here.
        $this->notifications->failWith = new RuntimeException('provider down');
        $this->postJson("/api/invoices/{$id}/send", [], $sendKey)->assertAccepted()->assertJsonPath('data.status', 'sending');

        // 3. The client retries the send with the same key: replayed, nothing runs again.
        $this->postJson("/api/invoices/{$id}/send", [], $sendKey)->assertAccepted()->assertHeader('Idempotent-Replayed', 'true');

        // 4. Another client sends without a key: idempotent by nature, no email.
        $this->postJson("/api/invoices/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sending');
        self::assertSame([], $this->notifications->sent);

        // 5. The provider recovers; 15 minutes later the retry job delivers the email.
        $this->notifications->failWith = null;
        $this->travel(16)->minutes();
        $this->artisan('invoices:retry-stuck-sending')->assertSuccessful();
        self::assertCount(1, $this->notifications->sent);
        self::assertSame($id, $this->notifications->sent[0]->resourceId->toString());

        // 6. The delivery webhook arrives, then again (providers retry).
        $this->deliveryWebhook($id)->assertNoContent();
        $this->deliveryWebhook($id)->assertNoContent();

        // 7. The final state, and nothing more was sent along the way.
        $this->getJson("/api/invoices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent-to-client')
            ->assertJsonPath('data.total_price', 3999);
        $this->postJson("/api/invoices/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent-to-client');
        $this->travel(1)->hours();
        $this->artisan('invoices:retry-stuck-sending')->expectsOutputToContain('Re-sent: 0')->assertSuccessful();
        self::assertCount(1, $this->notifications->sent, 'Exactly one email reached the provider.');

        // 8. A day later the keys are gone; the invoice is not.
        $this->travel(1)->days();
        $this->artisan('idempotency:prune')->assertSuccessful();
        $this->assertDatabaseCount('idempotency_keys', 0);
        self::assertSame('sent-to-client', $this->statusOf($id));
    }
}
