<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final class InvalidStatusTransition extends InvoiceDomainException
{
    public static function between(InvoiceId $id, StatusEnum $from, StatusEnum $to): self
    {
        return new self(
            "Invoice [{$id}] cannot move from [{$from->value}] to [{$to->value}].",
        );
    }

    public static function attemptsLeft(InvoiceId $id, int $used, int $max): self
    {
        return new self("Invoice [{$id}] still has send attempts left ({$used} of {$max} used).");
    }
}
