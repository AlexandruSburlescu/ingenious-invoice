<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final class SendAttemptsExhausted extends InvoiceDomainException
{
    public static function forInvoice(InvoiceId $id, int $max): self
    {
        return new self("Invoice [{$id}] has used all {$max} send attempts.");
    }
}
