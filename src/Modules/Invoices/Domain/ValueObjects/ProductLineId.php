<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Ramsey\Uuid\Uuid;
use Stringable;

final readonly class ProductLineId implements Stringable
{
    private function __construct(public string $value) {}

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public static function fromString(string $value): self
    {
        if (! Uuid::isValid($value)) {
            throw InvalidInvoiceData::invalidId($value);
        }

        if (Uuid::fromString($value)->equals(Uuid::fromString(Uuid::NIL))) {
            throw InvalidInvoiceData::nilId();
        }

        return new self(strtolower($value));
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
