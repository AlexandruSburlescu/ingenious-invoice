<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Stringable;

final readonly class InvoiceId implements Stringable
{
    private function __construct(public string $value) {}

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    /**
     * Normalises to lowercase so "ABC..." and "abc..." address the same invoice
     * (string comparison in the database is case-sensitive on some drivers).
     */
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

    public static function fromUuid(UuidInterface $uuid): self
    {
        return new self($uuid->toString());
    }

    public function toUuid(): UuidInterface
    {
        return Uuid::fromString($this->value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
