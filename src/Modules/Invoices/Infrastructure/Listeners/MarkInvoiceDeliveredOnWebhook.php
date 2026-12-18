<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Listeners;

use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * Runs synchronously on purpose: the webhook only answers 204 once the status
 * change is committed. If the database is down the request fails and the
 * provider retries, instead of a queued job silently losing the confirmation.
 */
final readonly class MarkInvoiceDeliveredOnWebhook
{
    public function __construct(
        private MarkInvoiceDeliveredHandler $handler,
    ) {}

    public function handle(WebhookDeliveredEvent $event): void
    {
        $this->handler->handle(new MarkInvoiceDeliveredCommand($event->resourceId->toString()));
    }
}
