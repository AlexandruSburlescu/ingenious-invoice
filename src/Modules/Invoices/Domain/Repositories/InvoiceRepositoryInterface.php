<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Repositories;

use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

/**
 * What the domain needs from storage. The Eloquent implementation lives in Infrastructure.
 */
interface InvoiceRepositoryInterface
{
    public function find(InvoiceId $id): ?Invoice;

    /**
     * Loads the invoice and holds a write lock on it until the surrounding
     * transaction ends. Must be called inside a transaction.
     */
    public function findForUpdate(InvoiceId $id): ?Invoice;

    public function save(Invoice $invoice): void;
}
