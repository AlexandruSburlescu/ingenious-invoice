<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use Modules\Invoices\Application\Views\InvoiceView;

final readonly class SendResult
{
    /**
     * @param  bool  $newlySent  false when the invoice was already sending or sent (idempotent repeat)
     */
    public function __construct(
        public InvoiceView $invoice,
        public bool $newlySent,
    ) {}
}
