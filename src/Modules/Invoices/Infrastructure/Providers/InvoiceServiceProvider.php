<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Invoices\Application\Ports\ClockInterface;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Infrastructure\Console\RetryStuckSendingInvoicesConsoleCommand;
use Modules\Invoices\Infrastructure\Listeners\MarkInvoiceDeliveredOnWebhook;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\EloquentInvoiceRepository;
use Modules\Invoices\Infrastructure\Support\LaravelTransactionManager;
use Modules\Invoices\Infrastructure\Support\SystemClock;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * The module's single wiring point: each port gets its adapter, the module
 * subscribes to the one event it cares about, and schedules its recovery job. Adding another module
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
        $this->app->singleton(ClockInterface::class, SystemClock::class);
    }

    public function boot(): void
    {
        Event::listen(WebhookDeliveredEvent::class, MarkInvoiceDeliveredOnWebhook::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RetryStuckSendingInvoicesConsoleCommand::class]);
        }

        // Each invoice is retried 15 minutes after its last attempt, giving a slow
        // provider or webhook that long to confirm. Running every minute keeps the
        // real delay at 15-16 minutes (every 5 would make it 15-20); the check is
        // one indexed query, and the per-invoice claim prevents double sends.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('invoices:retry-stuck-sending')
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
