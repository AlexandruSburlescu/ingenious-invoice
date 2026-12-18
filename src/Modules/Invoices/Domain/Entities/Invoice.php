<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Entities;

use DateTimeImmutable;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\Exceptions\SendAttemptsExhausted;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * Aggregate root. The only way to change an invoice, and the owner of its rules.
 *
 *   draft ──markSending──▶ sending ──markSentToClient──▶ sent-to-client
 *                           │  ▲
 *        recordSendAttempt  └──┘  (retry, at most MAX_SEND_ATTEMPTS in total)
 *                           │
 *   draft ◀──abandonSending─┘     (only once every attempt is used up)
 */
final class Invoice
{
    /** Hand-over attempts (the first send included) before a human has to look at it. */
    public const int MAX_SEND_ATTEMPTS = 5;

    /** Lines never change after creation, so the total is computed (and range-checked) once. */
    private readonly int $totalPrice;

    /**
     * @param  list<ProductLine>  $productLines
     */
    private function __construct(
        private readonly InvoiceId $id,
        private readonly CustomerName $customerName,
        private readonly CustomerEmail $customerEmail,
        private StatusEnum $status,
        private readonly array $productLines,
        private int $sendAttempts,
        private ?DateTimeImmutable $lastSendAttemptAt,
    ) {
        // Only a draft may be empty: an invoice can only leave draft with lines.
        if ($status !== StatusEnum::Draft && $productLines === []) {
            throw InvalidInvoiceData::inconsistentState("[{$status->value}] invoice [{$id}] has no product lines");
        }

        $this->assertConsistentSendAttempts();
        $this->totalPrice = self::sum($productLines);
    }

    /**
     * A new invoice always starts as a draft, whatever the caller wanted.
     *
     * @param  array<mixed>  $productLines  ProductLine objects; may be empty
     */
    public static function create(
        InvoiceId $id,
        CustomerName $customerName,
        CustomerEmail $customerEmail,
        array $productLines,
    ): self {
        return new self($id, $customerName, $customerEmail, StatusEnum::Draft, self::validLines($productLines), 0, null);
    }

    /**
     * Rebuilds an invoice from storage. Not a business operation, but the same
     * invariants apply: corrupt or inconsistent rows fail loudly instead of
     * turning into a half-valid invoice.
     *
     * @param  array<mixed>  $productLines  ProductLine objects
     */
    public static function reconstitute(
        InvoiceId $id,
        CustomerName $customerName,
        CustomerEmail $customerEmail,
        StatusEnum $status,
        array $productLines,
        int $sendAttempts = 0,
        ?DateTimeImmutable $lastSendAttemptAt = null,
    ): self {
        return new self($id, $customerName, $customerEmail, $status, self::validLines($productLines), $sendAttempts, $lastSendAttemptAt);
    }

    /**
     * @throws InvalidStatusTransition when not a draft
     * @throws InvoiceNotReadyToSend when there is nothing to bill
     */
    public function markSending(DateTimeImmutable $at): void
    {
        $this->assertStatus(StatusEnum::Draft, StatusEnum::Sending);

        if (! $this->hasSendableProductLines()) {
            throw InvoiceNotReadyToSend::withoutProductLines($this->id);
        }

        $this->status = StatusEnum::Sending;
        $this->sendAttempts = 1;
        $this->lastSendAttemptAt = $at;
    }

    /**
     * Another hand-over attempt for an invoice still waiting for its delivery confirmation.
     *
     * @throws InvalidStatusTransition unless sending
     * @throws SendAttemptsExhausted when every attempt is already used
     */
    public function recordSendAttempt(DateTimeImmutable $at): void
    {
        $this->assertStatus(StatusEnum::Sending, StatusEnum::Sending);

        if (! $this->hasSendAttemptsLeft()) {
            throw SendAttemptsExhausted::forInvoice($this->id, self::MAX_SEND_ATTEMPTS);
        }

        $this->sendAttempts++;
        $this->lastSendAttemptAt = $at;
    }

    /**
     * Gives the invoice back to a human after every attempt went unconfirmed.
     * The only way back to draft, and deliberately hard to reach.
     *
     * @throws InvalidStatusTransition unless sending
     * @throws InvalidStatusTransition when attempts are still left
     */
    public function abandonSending(): void
    {
        $this->assertStatus(StatusEnum::Sending, StatusEnum::Draft);

        if ($this->hasSendAttemptsLeft()) {
            throw InvalidStatusTransition::attemptsLeft($this->id, $this->sendAttempts, self::MAX_SEND_ATTEMPTS);
        }

        $this->status = StatusEnum::Draft;
        $this->sendAttempts = 0;
        $this->lastSendAttemptAt = null;
    }

    public function hasSendAttemptsLeft(): bool
    {
        return $this->sendAttempts < self::MAX_SEND_ATTEMPTS;
    }

    /**
     * Has a send already been started? Used to make repeated sends idempotent.
     */
    public function isSendingOrSent(): bool
    {
        return $this->status !== StatusEnum::Draft;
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
        return $this->totalPrice;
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

    public function sendAttempts(): int
    {
        return $this->sendAttempts;
    }

    public function lastSendAttemptAt(): ?DateTimeImmutable
    {
        return $this->lastSendAttemptAt;
    }

    /**
     * @return list<ProductLine>
     */
    public function productLines(): array
    {
        return $this->productLines;
    }

    /**
     * PHP arrays are untyped, so the element type is checked at runtime.
     *
     * @param  array<mixed>  $lines
     * @return list<ProductLine>
     */
    private static function validLines(array $lines): array
    {
        $valid = [];

        foreach ($lines as $line) {
            if (! $line instanceof ProductLine) {
                throw InvalidInvoiceData::notAProductLine($line);
            }

            $valid[] = $line;
        }

        return $valid;
    }

    /**
     * Checked before each addition: PHP would otherwise silently turn an overflowing int into a float.
     *
     * @param  list<ProductLine>  $lines
     */
    private static function sum(array $lines): int
    {
        $total = 0;

        foreach ($lines as $line) {
            if ($line->totalUnitPrice() > PHP_INT_MAX - $total) {
                throw InvalidInvoiceData::totalOverflow();
            }

            $total += $line->totalUnitPrice();
        }

        return $total;
    }

    /**
     * A draft has never been sent (or was given back); anything else has
     * between 1 and MAX attempts and knows when the last one happened.
     */
    private function assertConsistentSendAttempts(): void
    {
        $consistent = $this->status === StatusEnum::Draft
            ? $this->sendAttempts === 0 && $this->lastSendAttemptAt === null
            : $this->sendAttempts >= 1 && $this->sendAttempts <= self::MAX_SEND_ATTEMPTS && $this->lastSendAttemptAt !== null;

        if (! $consistent) {
            throw InvalidInvoiceData::inconsistentState(
                "[{$this->status->value}] invoice [{$this->id}] has {$this->sendAttempts} send attempt(s)"
                .($this->lastSendAttemptAt === null ? ' and no attempt time' : ''),
            );
        }
    }

    private function assertStatus(StatusEnum $expected, StatusEnum $target): void
    {
        if ($this->status !== $expected) {
            throw InvalidStatusTransition::between($this->id, $this->status, $target);
        }
    }
}
