<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final class InvoiceNotReadyToSend extends InvoiceDomainException
{
    public static function withoutProductLines(InvoiceId $id): self
    {
        return new self("Invoice [{$id}] has no product lines and cannot be sent.");
    }
}
