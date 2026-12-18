<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

/**
 * Deliberately has no id or status: both are decided by the domain.
 */
final readonly class CreateInvoiceCommand
{
    /**
     * @param  list<ProductLineInput>  $productLines
     */
    public function __construct(
        public string $customerName,
        public string $customerEmail,
        public array $productLines = [],
    ) {}
}
