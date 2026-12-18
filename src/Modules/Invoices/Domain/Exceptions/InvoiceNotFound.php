<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final class InvoiceNotFound extends InvoiceDomainException
{
    public static function withId(InvoiceId $id): self
    {
        return new self("Invoice [{$id}] was not found.");
    }
}
