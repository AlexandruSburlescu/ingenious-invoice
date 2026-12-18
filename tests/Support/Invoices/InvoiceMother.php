<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * Ready-made invoices in each state, so tests read as "given a sending invoice...".
 */
final class InvoiceMother
{
    /**
     * @param  list<array{0: string, 1: int, 2: int}>|null  $lines  [name, quantity, unitPrice]
     */
    public static function draft(?array $lines = null): Invoice
    {
        $lines ??= [['Widget', 2, 1500], ['Gadget', 1, 999]];

        return Invoice::create(
            InvoiceId::generate(),
            new CustomerName('Jane Doe'),
            new CustomerEmail('jane@example.com'),
            array_map(static fn (array $l): ProductLine => ProductLine::create($l[0], $l[1], $l[2]), $lines),
        );
    }

    public static function empty(): Invoice
    {
        return self::draft([]);
    }

    /** A fixed moment, so tests never depend on the real clock. */
    public static function at(string $time = '2026-01-01 12:00:00'): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public static function sending(?DateTimeImmutable $at = null): Invoice
    {
        $invoice = self::draft();
        $invoice->markSending($at ?? self::at());

        return $invoice;
    }

    public static function sentToClient(): Invoice
    {
        $invoice = self::sending();
        $invoice->markSentToClient();

        return $invoice;
    }
}
