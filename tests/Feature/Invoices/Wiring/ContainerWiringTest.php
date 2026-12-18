<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Wiring;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Modules\Invoices\Application\Commands\CreateInvoiceHandler;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Application\Queries\GetInvoiceHandler;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Infrastructure\Listeners\MarkInvoiceDeliveredOnWebhook;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\EloquentInvoiceRepository;
use Modules\Invoices\Infrastructure\Support\LaravelTransactionManager;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ContainerWiringTest extends TestCase
{
    /**
     * @param  class-string  $port
     * @param  class-string  $adapter
     */
    #[DataProvider('ports')]
    public function testEachPortResolvesToItsAdapter(string $port, string $adapter): void
    {
        self::assertInstanceOf($adapter, $this->app->make($port));
    }

    /** @return iterable<string, array{class-string, class-string}> */
    public static function ports(): iterable
    {
        yield 'repository' => [InvoiceRepositoryInterface::class, EloquentInvoiceRepository::class];
        yield 'notifier' => [InvoiceNotifierInterface::class, NotificationFacadeInvoiceNotifier::class];
        yield 'transactions' => [TransactionManagerInterface::class, LaravelTransactionManager::class];
    }

    /**
     * @param  class-string  $port
     */
    #[DataProvider('ports')]
    public function testEachPortIsFreshPerRequestOrJob(string $port): void
    {
        $first = $this->app->make($port);
        self::assertSame($first, $this->app->make($port), 'Shared within one request.');

        $this->app->forgetScopedInstances(); // what Laravel does between requests / queued jobs

        self::assertNotSame($first, $this->app->make($port), 'Fresh in the next one.');
    }

    /**
     * @param  class-string  $handler
     */
    #[DataProvider('handlers')]
    public function testEveryUseCaseCanBeBuiltByTheContainer(string $handler): void
    {
        self::assertInstanceOf($handler, $this->app->make($handler));
    }

    /** @return iterable<string, array{class-string}> */
    public static function handlers(): iterable
    {
        yield 'create' => [CreateInvoiceHandler::class];
        yield 'get' => [GetInvoiceHandler::class];
        yield 'send' => [SendInvoiceHandler::class];
        yield 'mark delivered' => [MarkInvoiceDeliveredHandler::class];
    }

    public function testTheWebhookListenerIsRegisteredExactlyOnce(): void
    {
        Event::fake([WebhookDeliveredEvent::class]);
        Event::assertListening(WebhookDeliveredEvent::class, MarkInvoiceDeliveredOnWebhook::class);

        $registrations = array_filter(
            $this->app['events']->getRawListeners()[WebhookDeliveredEvent::class] ?? [],
            static fn (mixed $listener): bool => $listener === MarkInvoiceDeliveredOnWebhook::class,
        );
        self::assertCount(1, $registrations);
    }

    public function testTheListenerRunsSynchronously(): void
    {
        self::assertNotContains(ShouldQueue::class, class_implements(MarkInvoiceDeliveredOnWebhook::class));
    }
}
