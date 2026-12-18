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
    /** RFC 5321: an address can be at most 254 octets (bytes, not characters). */
    public const int MAX_LENGTH = 254;

    public string $value;

    public function __construct(string $value)
    {
        $value = trim($value);

        if (strlen($value) > self::MAX_LENGTH || ! self::isValid($value)) {
            throw InvalidInvoiceData::invalidCustomerEmail($value);
        }

        $this->value = $value;
    }

    private static function isValid(string $value): bool
    {
        $at = strrpos($value, '@');

        // Nothing after the "@": idn_to_ascii('') would throw rather than return false.
        if ($at === false || $at === strlen($value) - 1) {
            return false;
        }

        $asciiDomain = idn_to_ascii(
            substr($value, $at + 1),
            IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );

        return $asciiDomain !== false && filter_var(
            substr($value, 0, $at).'@'.$asciiDomain,
            FILTER_VALIDATE_EMAIL,
            FILTER_FLAG_EMAIL_UNICODE,
        ) !== false;
    }
}
