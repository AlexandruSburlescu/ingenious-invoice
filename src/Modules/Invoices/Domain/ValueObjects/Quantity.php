<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

final readonly class Quantity
{
    /** Upper bound of the 32-bit `integer` column that stores it. */
    public const int MAX = 2_147_483_647;

    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw InvalidInvoiceData::nonPositive('Quantity', $value);
        }

        if ($value > self::MAX) {
            throw InvalidInvoiceData::tooLarge('Quantity', self::MAX);
        }
    }
}
