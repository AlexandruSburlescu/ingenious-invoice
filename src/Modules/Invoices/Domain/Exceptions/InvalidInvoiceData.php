<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

final class InvalidInvoiceData extends InvoiceDomainException
{
    public static function invalidId(string $value): self
    {
        return new self("Invalid identifier [{$value}].");
    }

    public static function emptyCustomerName(): self
    {
        return new self('Customer name must not be empty.');
    }

    public static function customerNameTooLong(int $max): self
    {
        return new self("Customer name must not exceed {$max} characters.");
    }

    public static function invalidCustomerEmail(string $value): self
    {
        return new self("Invalid customer email [{$value}].");
    }

    public static function emptyProductName(): self
    {
        return new self('Product name must not be empty.');
    }

    public static function productNameTooLong(int $max): self
    {
        return new self("Product name must not exceed {$max} characters.");
    }

    public static function nonPositive(string $field, int $value): self
    {
        return new self("{$field} must be a positive integer, got {$value}.");
    }

    public static function tooLarge(string $field, int $max): self
    {
        return new self("{$field} must not exceed {$max}.");
    }

    public static function nilId(): self
    {
        return new self('The nil UUID is not a valid identifier.');
    }

    public static function notAProductLine(mixed $value): self
    {
        return new self('Expected a ProductLine, got '.get_debug_type($value).'.');
    }

    public static function inconsistentState(string $reason): self
    {
        return new self("Inconsistent invoice state: {$reason}.");
    }

    public static function totalOverflow(): self
    {
        return new self('Invoice total exceeds the supported range.');
    }
}
