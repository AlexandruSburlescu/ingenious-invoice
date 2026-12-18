<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use Modules\Invoices\Application\Commands\CreateInvoiceCommand;
use Modules\Invoices\Application\Commands\CreateInvoiceHandler;
use Modules\Invoices\Application\Commands\ProductLineInput;
use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use PHPUnit\Framework\Attributes\DataProvider;

final class CreateInvoiceHandlerTest extends HandlerTestCase
{
    private function create(CreateInvoiceCommand $command): InvoiceView
    {
        return (new CreateInvoiceHandler($this->invoices))->handle($command);
    }

    public function testCreatesAndStoresADraftWithComputedTotals(): void
    {
        $view = $this->create(new CreateInvoiceCommand(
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
        $view = $this->create(new CreateInvoiceCommand('Jane', 'jane@example.com'));

        self::assertSame([], $view->productLines);
        self::assertSame(0, $view->totalPrice);
        self::assertSame(1, $this->invoices->count());
    }

    public function testViewCarriesTheStoredInvoice(): void
    {
        $view = $this->create(new CreateInvoiceCommand('  Jane Doe ', 'jane@example.com', [new ProductLineInput('Widget', 1, 5)]));

        self::assertSame('Jane Doe', $view->customerName);
        self::assertSame('jane@example.com', $view->customerEmail);
        self::assertTrue(InvoiceId::fromString($view->id)->equals($this->invoices->find(InvoiceId::fromString($view->id))->id()));
    }

    public function testEveryInvoiceGetsItsOwnId(): void
    {
        $a = $this->create(new CreateInvoiceCommand('Jane', 'jane@example.com'));
        $b = $this->create(new CreateInvoiceCommand('Jane', 'jane@example.com'));

        self::assertNotSame($a->id, $b->id);
        self::assertSame(2, $this->invoices->count());
    }

    public function testLinesKeepTheOrderTheyWereGivenIn(): void
    {
        $names = ['zeta', 'alpha', 'mu'];

        $view = $this->create(new CreateInvoiceCommand(
            'Jane',
            'jane@example.com',
            array_map(static fn (string $n): ProductLineInput => new ProductLineInput($n, 1, 1), $names),
        ));

        self::assertSame($names, array_map(static fn ($l): string => $l->name, $view->productLines));
        self::assertSame($names, array_map(
            static fn ($l): string => $l->name,
            $this->invoices->find(InvoiceId::fromString($view->id))->productLines(),
        ));
    }

    #[DataProvider('invalidCommands')]
    public function testInvalidCustomerDetailsStoreNothing(CreateInvoiceCommand $command): void
    {
        try {
            $this->create($command);
            self::fail('Expected InvalidInvoiceData.');
        } catch (InvalidInvoiceData) {
            self::assertSame(0, $this->invoices->count());
        }
    }

    /** @return iterable<string, array{CreateInvoiceCommand}> */
    public static function invalidCommands(): iterable
    {
        yield 'blank name' => [new CreateInvoiceCommand('  ', 'jane@example.com')];
        yield 'invalid email' => [new CreateInvoiceCommand('Jane', 'not-an-email')];
        yield 'blank line name' => [new CreateInvoiceCommand('Jane', 'jane@example.com', [new ProductLineInput(' ', 1, 1)])];
    }

    public function testInvalidInputStoresNothing(): void
    {
        try {
            $this->create(new CreateInvoiceCommand(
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
