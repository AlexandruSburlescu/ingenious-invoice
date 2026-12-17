<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

final readonly class CustomerName
{
    public const int MAX_LENGTH = 255;

    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '') {
            throw InvalidInvoiceData::emptyCustomerName();
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw InvalidInvoiceData::customerNameTooLong(self::MAX_LENGTH);
        }

        $this->value = $value;
    }
}
