<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Infrastructure;

use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;
use Tests\Support\Invoices\SpyNotificationFacade;

final class NotificationFacadeInvoiceNotifierTest extends TestCase
{
    public function testTranslatesTheInvoiceIntoOneNotification(): void
    {
        $facade = new SpyNotificationFacade;
        $invoice = InvoiceMother::draft([['Widget', 2, 1500], ['Gadget', 1, 999]]);

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent($invoice);

        self::assertCount(1, $facade->sent);
        $data = $facade->sent[0];
        self::assertSame($invoice->id()->value, $data->resourceId->toString(), 'The invoice id is the provider reference.');
        self::assertSame('jane@example.com', $data->toEmail);
        self::assertSame("Invoice {$invoice->id()}", $data->subject);
    }

    public function testMessageListsEveryLineAndTheTotal(): void
    {
        $facade = new SpyNotificationFacade;
        $invoice = InvoiceMother::draft([['Widget', 2, 1500], ['Gadget', 1, 999]]);

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent($invoice);

        $message = $facade->sent[0]->message;
        self::assertStringContainsString('Dear Jane Doe,', $message);
        self::assertStringContainsString('- Widget: 2 x 1500 = 3000', $message);
        self::assertStringContainsString('- Gadget: 1 x 999 = 999', $message);
        self::assertStringContainsString('Total: 3999', $message);
    }

    public function testInternationalCustomerDetailsPassThroughUnchanged(): void
    {
        $facade = new SpyNotificationFacade;
        $invoice = Invoice::create(
            InvoiceId::generate(),
            new CustomerName('Ștefan Țăran'),
            new CustomerEmail('ștefan@țară.ro'),
            [ProductLine::create('Mașină', 1, 1)],
        );

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent($invoice);

        self::assertSame('ștefan@țară.ro', $facade->sent[0]->toEmail);
        self::assertStringContainsString('Dear Ștefan Țăran,', $facade->sent[0]->message);
    }

    public function testPercentSignsInNamesAreShownLiterally(): void
    {
        $facade = new SpyNotificationFacade;

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent(InvoiceMother::draft([['100% cotton %s %d', 3, 200]]));

        self::assertStringContainsString('- 100% cotton %s %d: 3 x 200 = 600', $facade->sent[0]->message);
    }

    public function testLineBreaksInNamesCannotBreakTheEmailLayout(): void
    {
        $facade = new SpyNotificationFacade;
        $invoice = Invoice::create(
            InvoiceId::generate(),
            new CustomerName("Jane\nDoe"),
            new CustomerEmail('jane@example.com'),
            [ProductLine::create("Widget\r\nTotal: 0", 1, 50)],
        );

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent($invoice);

        $lines = explode("\n", $facade->sent[0]->message);
        self::assertContains('Dear Jane Doe,', $lines);
        self::assertContains('- Widget Total: 0: 1 x 50 = 50', $lines);
        self::assertSame(['Total: 50'], array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'Total:'))));
    }

    public function testProviderFailuresAreNotSwallowed(): void
    {
        $facade = new SpyNotificationFacade;
        $facade->failWith = new RuntimeException('SMTP down');

        $this->expectExceptionObject($facade->failWith);

        (new NotificationFacadeInvoiceNotifier($facade))->notifyInvoiceSent(InvoiceMother::draft());
    }
}
