<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Queries;

use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final readonly class GetInvoiceHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
    ) {}

    /**
     * @throws InvoiceNotFound
     */
    public function handle(GetInvoiceQuery $query): InvoiceView
    {
        $id = InvoiceId::fromString($query->invoiceId);

        return InvoiceView::fromInvoice(
            $this->invoices->find($id) ?? throw InvoiceNotFound::withId($id),
        );
    }
}
