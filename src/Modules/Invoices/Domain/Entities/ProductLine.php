<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Entities;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\ProductLineId;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

/**
 * A line inside the Invoice aggregate. Only reachable through its Invoice.
 *
 * Quantity and unit price are value objects that refuse non-positive values,
 * so a line that breaks the "positive integers" rule cannot exist at all.
 */
final readonly class ProductLine
{
    public const int MAX_NAME_LENGTH = 255;

    public string $name;

    public function __construct(
        public ProductLineId $id,
        string $name,
        public Quantity $quantity,
        public UnitPrice $unitPrice,
    ) {
        $name = trim($name);

        if ($name === '') {
            throw InvalidInvoiceData::emptyProductName();
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw InvalidInvoiceData::productNameTooLong(self::MAX_NAME_LENGTH);
        }

        $this->name = $name;
    }

    public static function create(string $name, int $quantity, int $unitPrice): self
    {
        return new self(
            ProductLineId::generate(),
            $name,
            new Quantity($quantity),
            new UnitPrice($unitPrice),
        );
    }

    /**
     * Both factors are capped at 2^31-1, so the product (< 2^62) always fits in a 64-bit int.
     */
    public function totalUnitPrice(): int
    {
        return $this->quantity->value * $this->unitPrice->value;
    }
}
