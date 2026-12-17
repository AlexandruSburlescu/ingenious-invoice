<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

final readonly class CustomerEmail
{
    public const int MAX_LENGTH = 255;

    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if (
            mb_strlen($value) > self::MAX_LENGTH
            || filter_var($value, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw InvalidInvoiceData::invalidCustomerEmail($value);
        }

        $this->value = $value;
    }
}
