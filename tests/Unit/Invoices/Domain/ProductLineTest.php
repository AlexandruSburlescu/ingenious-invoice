<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\TestCase;

final class ProductLineTest extends TestCase
{
    public function testTotalUnitPriceIsQuantityTimesUnitPrice(): void
    {
        $line = ProductLine::create('Widget', 3, 1250);

        self::assertSame(3750, $line->totalUnitPrice());
    }

    public function testTotalUnitPriceAtMaximumValuesStaysAnInteger(): void
    {
        $line = ProductLine::create('Widget', Quantity::MAX, UnitPrice::MAX);

        self::assertSame(Quantity::MAX * UnitPrice::MAX, $line->totalUnitPrice());
        self::assertIsInt($line->totalUnitPrice());
    }

    public function testNameIsTrimmed(): void
    {
        self::assertSame('Widget', ProductLine::create('  Widget ', 1, 1)->name);
    }

    public function testEachLineGetsItsOwnId(): void
    {
        self::assertNotSame(
            ProductLine::create('A', 1, 1)->id->value,
            ProductLine::create('A', 1, 1)->id->value,
        );
    }

    public function testEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create('   ', 1, 1);
    }

    public function testTooLongNameIsRejected(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create(str_repeat('x', ProductLine::MAX_NAME_LENGTH + 1), 1, 1);
    }

    public function testNonPositiveQuantityIsRejected(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create('Widget', 0, 100);
    }

    public function testNonPositiveUnitPriceIsRejected(): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create('Widget', 1, 0);
    }
}
