<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\CreateInvoiceCommand;
use Modules\Invoices\Application\Commands\CreateInvoiceHandler;
use Modules\Invoices\Application\Commands\ProductLineInput;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final class CreateInvoiceHandlerTest extends HandlerTestCase
{
    public function testCreatesAndStoresADraftWithComputedTotals(): void
    {
        $view = (new CreateInvoiceHandler($this->invoices))->handle(new CreateInvoiceCommand(
            'Jane Doe',
            'jane@example.com',
            [new ProductLineInput('Widget', 2, 1500), new ProductLineInput('Gadget', 3, 100)],
        ));

        self::assertSame('draft', $view->status);
        self::assertSame(3300, $view->totalPrice);
        self::assertSame([3000, 300], array_map(static fn ($l): int => $l->totalUnitPrice, $view->productLines));

        $stored = $this->invoices->find(InvoiceId::fromString($view->id));
        self::assertNotNull($stored);
        self::assertSame(StatusEnum::Draft, $stored->status());
        self::assertCount(2, $stored->productLines());
    }

    public function testCreatesAnInvoiceWithoutLines(): void
    {
        $view = (new CreateInvoiceHandler($this->invoices))->handle(new CreateInvoiceCommand('Jane', 'jane@example.com'));

        self::assertSame([], $view->productLines);
        self::assertSame(0, $view->totalPrice);
        self::assertSame(1, $this->invoices->count());
    }

    public function testInvalidInputStoresNothing(): void
    {
        try {
            (new CreateInvoiceHandler($this->invoices))->handle(new CreateInvoiceCommand(
                'Jane',
                'jane@example.com',
                [new ProductLineInput('Widget', 1, 100), new ProductLineInput('Broken', 0, 100)],
            ));
            self::fail('Expected InvalidInvoiceData.');
        } catch (InvalidInvoiceData) {
            self::assertSame(0, $this->invoices->count());
        }
    }
}
