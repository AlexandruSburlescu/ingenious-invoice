<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;

final readonly class CreateInvoiceHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
    ) {}

    public function handle(CreateInvoiceCommand $command): InvoiceView
    {
        $invoice = Invoice::create(
            InvoiceId::generate(),
            new CustomerName($command->customerName),
            new CustomerEmail($command->customerEmail),
            array_map(
                static fn (ProductLineInput $line): ProductLine => ProductLine::create(
                    $line->name,
                    $line->quantity,
                    $line->unitPrice,
                ),
                $command->productLines,
            ),
        );

        $this->invoices->save($invoice);

        return InvoiceView::fromInvoice($invoice);
    }
}
