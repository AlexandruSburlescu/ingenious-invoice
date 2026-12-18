<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Ports;

use Modules\Invoices\Domain\Entities\Invoice;

/**
 * What the Invoices module needs from "something that emails customers".
 * Keeps the Notifications module's API types out of Domain and Application.
 */
interface InvoiceNotifierInterface
{
    /**
     * Hands the invoice email over for delivery. Delivery itself is confirmed
     * later and asynchronously (WebhookDeliveredEvent).
     *
     * The invoice id is passed as the provider reference, so repeated calls for
     * the same invoice can be de-duplicated on the provider side.
     *
     * @throws \Throwable when the hand-over fails
     */
    public function notifyInvoiceSent(Invoice $invoice): void;
}
