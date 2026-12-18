<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Testing\TestResponse;
use Modules\Notifications\Api\NotificationFacadeInterface;
use Tests\Support\Invoices\SpyNotificationFacade;
use Tests\TestCase;

abstract class InvoiceFeatureTestCase extends TestCase
{
    protected SpyNotificationFacade $notifications;

    protected function setUp(): void
    {
        parent::setUp();

        // Replace the Notifications module at its public API only; everything else is real.
        $this->notifications = new SpyNotificationFacade;
        $this->app->instance(NotificationFacadeInterface::class, $this->notifications);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return array_replace([
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [
                ['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500],
                ['name' => 'Gadget', 'quantity' => 1, 'unit_price' => 999],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createInvoice(array $overrides = []): string
    {
        return $this->postJson('/api/invoices', $this->payload($overrides))
            ->assertCreated()
            ->json('data.id');
    }

    protected function sendInvoice(string $id): TestResponse
    {
        return $this->postJson("/api/invoices/{$id}/send");
    }

    protected function deliveryWebhook(string $id): TestResponse
    {
        return $this->getJson("/api/notification/hook/delivered/{$id}");
    }

    protected function statusOf(string $id): string
    {
        return $this->getJson("/api/invoices/{$id}")->assertOk()->json('data.status');
    }
}
