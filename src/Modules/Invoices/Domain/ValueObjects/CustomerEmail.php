<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;

/**
 * Accepts internationalised addresses (jöhn@exämple.ro): PHP's email filter is
 * ASCII-only for the domain, so the domain is converted to punycode for the
 * check, while the address is stored exactly as the customer typed it.
 */
final readonly class CustomerEmail
{
    /** RFC 5321: an address can be at most 254 characters. */
    public const int MAX_LENGTH = 254;

    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if (mb_strlen($value) > self::MAX_LENGTH || ! self::isValid($value)) {
            throw InvalidInvoiceData::invalidCustomerEmail($value);
        }

        $this->value = $value;
    }

    private static function isValid(string $value): bool
    {
        $at = strrpos($value, '@');

        if ($at === false || $at === 0 || $at === strlen($value) - 1) {
            return false;
        }

        $asciiDomain = idn_to_ascii(
            substr($value, $at + 1),
            IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );

        if ($asciiDomain === false) {
            return false;
        }

        return filter_var(
            substr($value, 0, $at).'@'.$asciiDomain,
            FILTER_VALIDATE_EMAIL,
            FILTER_FLAG_EMAIL_UNICODE,
        ) !== false;
    }
}
