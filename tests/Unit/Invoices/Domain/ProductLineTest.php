<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Error;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\ProductLineId;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductLineTest extends TestCase
{
    // ---- totals ------------------------------------------------------------

    public function testTotalUnitPriceIsQuantityTimesUnitPrice(): void
    {
        $line = ProductLine::create('Widget', 3, 1250);

        self::assertSame(3750, $line->totalUnitPrice());
    }

    public function testTotalForASingleUnitIsTheUnitPrice(): void
    {
        self::assertSame(1999, ProductLine::create('Widget', 1, 1999)->totalUnitPrice());
    }

    public function testTotalUnitPriceAtMaximumValuesStaysAnInteger(): void
    {
        $line = ProductLine::create('Widget', Quantity::MAX, UnitPrice::MAX);

        self::assertSame(Quantity::MAX * UnitPrice::MAX, $line->totalUnitPrice());
        self::assertIsInt($line->totalUnitPrice());
    }

    // ---- identity ----------------------------------------------------------

    public function testEachNewLineGetsItsOwnId(): void
    {
        self::assertNotSame(
            ProductLine::create('A', 1, 1)->id->value,
            ProductLine::create('A', 1, 1)->id->value,
        );
    }

    public function testALineLoadedFromStorageKeepsItsId(): void
    {
        $id = ProductLineId::fromString('9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b');

        $line = new ProductLine($id, 'Widget', new Quantity(2), new UnitPrice(500));

        self::assertSame($id, $line->id);
        self::assertSame('Widget', $line->name);
        self::assertSame(2, $line->quantity->value);
        self::assertSame(500, $line->unitPrice->value);
        self::assertSame(1000, $line->totalUnitPrice());
    }

    // ---- name --------------------------------------------------------------

    public function testNameIsTrimmedButInnerSpacesAreKept(): void
    {
        self::assertSame('Big Widget', ProductLine::create("  Big Widget \t", 1, 1)->name);
    }

    public function testNameOfExactlyMaxLengthIsAccepted(): void
    {
        $name = str_repeat('x', ProductLine::MAX_NAME_LENGTH);

        self::assertSame($name, ProductLine::create($name, 1, 1)->name);
    }

    public function testNameLengthIsCountedInCharactersNotBytes(): void
    {
        // "ș" is 2 bytes in UTF-8; 255 of them are 510 bytes but still 255 characters.
        $name = str_repeat('ș', ProductLine::MAX_NAME_LENGTH);

        self::assertSame($name, ProductLine::create($name, 1, 1)->name);
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRejected(string $name): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create($name, 1, 1);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ["  \t\n "];
        yield 'one character too long' => [str_repeat('x', ProductLine::MAX_NAME_LENGTH + 1)];
        yield 'too long in multibyte characters' => [str_repeat('ș', ProductLine::MAX_NAME_LENGTH + 1)];
    }

    // ---- quantity & unit price ---------------------------------------------

    #[DataProvider('outOfRangeAmounts')]
    public function testOutOfRangeQuantityIsRejected(int $quantity): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create('Widget', $quantity, 100);
    }

    #[DataProvider('outOfRangeAmounts')]
    public function testOutOfRangeUnitPriceIsRejected(int $unitPrice): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLine::create('Widget', 1, $unitPrice);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRangeAmounts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'large negative' => [-2_147_483_647];
        yield 'one above column max' => [2_147_483_648];
    }

    public function testErrorMessageNamesTheOffendingField(): void
    {
        $this->expectExceptionMessage('Unit price must be a positive integer, got 0.');

        ProductLine::create('Widget', 1, 0);
    }

    // ---- immutability ------------------------------------------------------

    public function testALineCannotBeChangedAfterCreation(): void
    {
        $line = ProductLine::create('Widget', 2, 500);

        $this->expectException(Error::class);

        /** @phpstan-ignore-next-line deliberately writing a readonly property */
        $line->name = 'Changed';
    }

    public function testQuantityCannotBeChangedAfterCreation(): void
    {
        $line = ProductLine::create('Widget', 2, 500);

        $this->expectException(Error::class);

        /** @phpstan-ignore-next-line deliberately writing a readonly property */
        $line->quantity->value = 999;
    }
}
