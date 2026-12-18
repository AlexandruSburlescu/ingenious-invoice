<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Views;

use Modules\Invoices\Domain\Entities\ProductLine;

final readonly class ProductLineView
{
    public function __construct(
        public string $name,
        public int $quantity,
        public int $unitPrice,
        public int $totalUnitPrice,
    ) {}

    public static function fromProductLine(ProductLine $line): self
    {
        return new self(
            name: $line->name,
            quantity: $line->quantity->value,
            unitPrice: $line->unitPrice->value,
            totalUnitPrice: $line->totalUnitPrice(),
        );
    }
}
