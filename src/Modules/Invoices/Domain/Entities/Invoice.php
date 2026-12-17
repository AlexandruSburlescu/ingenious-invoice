<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Entities;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * Aggregate root. The only way to change an invoice, and the owner of its rules.
 *
 *   draft ──markSending──▶ sending ──markSentToClient──▶ sent-to-client
 */
final class Invoice
{
    /**
     * @param  list<ProductLine>  $productLines
     */
    private function __construct(
        private readonly InvoiceId $id,
        private readonly CustomerName $customerName,
        private readonly CustomerEmail $customerEmail,
        private StatusEnum $status,
        private readonly array $productLines,
    ) {
        foreach ($productLines as $line) {
            if (! $line instanceof ProductLine) {
                throw InvalidInvoiceData::notAProductLine($line);
            }
        }

        // Only a draft may be empty: an invoice can only leave draft with lines.
        if ($status !== StatusEnum::Draft && $productLines === []) {
            throw InvalidInvoiceData::inconsistentState("[{$status->value}] invoice [{$id}] has no product lines");
        }

        // Fail at the boundary rather than on the first read.
        $this->totalPrice();
    }

    /**
     * A new invoice always starts as a draft, whatever the caller wanted.
     *
     * @param  list<ProductLine>  $productLines  may be empty
     */
    public static function create(
        InvoiceId $id,
        CustomerName $customerName,
        CustomerEmail $customerEmail,
        array $productLines,
    ): self {
        return new self($id, $customerName, $customerEmail, StatusEnum::Draft, array_values($productLines));
    }

    /**
     * Rebuilds an invoice from storage. Not a business operation, but the same
     * invariants apply: corrupt or inconsistent rows fail loudly instead of
     * turning into a half-valid invoice.
     *
     * @param  list<ProductLine>  $productLines
     */
    public static function reconstitute(
        InvoiceId $id,
        CustomerName $customerName,
        CustomerEmail $customerEmail,
        StatusEnum $status,
        array $productLines,
    ): self {
        return new self($id, $customerName, $customerEmail, $status, array_values($productLines));
    }

    /**
     * @throws InvalidStatusTransition when not a draft
     * @throws InvoiceNotReadyToSend when there is nothing to bill
     */
    public function markSending(): void
    {
        $this->assertStatus(StatusEnum::Draft, StatusEnum::Sending);

        if (! $this->hasSendableProductLines()) {
            throw InvoiceNotReadyToSend::withoutProductLines($this->id);
        }

        $this->status = StatusEnum::Sending;
    }

    /**
     * @throws InvalidStatusTransition unless currently sending
     */
    public function markSentToClient(): void
    {
        $this->assertStatus(StatusEnum::Sending, StatusEnum::SentToClient);

        $this->status = StatusEnum::SentToClient;
    }

    /**
     * "Must contain product lines with positive quantity and unit price".
     * Positivity is an invariant of Quantity/UnitPrice (a non-positive line
     * cannot be constructed, not even from storage), so what is left to check
     * here is that there is at least one line.
     */
    public function hasSendableProductLines(): bool
    {
        return $this->productLines !== [];
    }

    public function totalPrice(): int
    {
        $total = 0;

        foreach ($this->productLines as $line) {
            $total += $line->totalUnitPrice();

            // PHP silently turns an overflowing int into a float.
            if (! is_int($total)) {
                throw InvalidInvoiceData::totalOverflow();
            }
        }

        return $total;
    }

    public function id(): InvoiceId
    {
        return $this->id;
    }

    public function customerName(): CustomerName
    {
        return $this->customerName;
    }

    public function customerEmail(): CustomerEmail
    {
        return $this->customerEmail;
    }

    public function status(): StatusEnum
    {
        return $this->status;
    }

    /**
     * @return list<ProductLine>
     */
    public function productLines(): array
    {
        return $this->productLines;
    }

    private function assertStatus(StatusEnum $expected, StatusEnum $target): void
    {
        if ($this->status !== $expected) {
            throw InvalidStatusTransition::between($this->id, $this->status, $target);
        }
    }
}
