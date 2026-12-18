<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

enum DeliveryOutcome: string
{
    case MarkedSentToClient = 'marked-sent-to-client';
    case AlreadySentToClient = 'already-sent-to-client';
    case NotSending = 'not-sending';
    case UnknownInvoice = 'unknown-invoice';
}
