<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Infrastructure\Listeners\MarkInvoiceDeliveredOnWebhook;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\EloquentInvoiceRepository;
use Modules\Invoices\Infrastructure\Support\LaravelTransactionManager;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * The module's single wiring point: each port gets its adapter, and the
 * module subscribes to the one event it cares about. Adding another module
 * to the app means adding one provider like this.
 */
final class InvoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a fresh instance per request or queued job (safe under Octane).
        $this->app->scoped(InvoiceRepositoryInterface::class, EloquentInvoiceRepository::class);
        $this->app->scoped(InvoiceNotifierInterface::class, NotificationFacadeInvoiceNotifier::class);
        $this->app->scoped(TransactionManagerInterface::class, LaravelTransactionManager::class);
    }

    public function boot(): void
    {
        Event::listen(WebhookDeliveredEvent::class, MarkInvoiceDeliveredOnWebhook::class);
    }
}
