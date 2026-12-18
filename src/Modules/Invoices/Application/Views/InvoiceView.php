<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Views;

use Modules\Invoices\Domain\Entities\Invoice;

/**
 * Read model handed to the outside world; never exposes the aggregate itself.
 */
final readonly class InvoiceView
{
    /**
     * @param  list<ProductLineView>  $productLines
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $customerName,
        public string $customerEmail,
        public array $productLines,
        public int $totalPrice,
    ) {}

    public static function fromInvoice(Invoice $invoice): self
    {
        return new self(
            id: $invoice->id()->value,
            status: $invoice->status()->value,
            customerName: $invoice->customerName()->value,
            customerEmail: $invoice->customerEmail()->value,
            productLines: array_map(ProductLineView::fromProductLine(...), $invoice->productLines()),
            totalPrice: $invoice->totalPrice(),
        );
    }
}
