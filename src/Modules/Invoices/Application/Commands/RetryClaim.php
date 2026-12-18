<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

/**
 * Why a listed invoice is not re-sent after all.
 */
enum RetryClaim
{
    /** Delivered, or already claimed by another run, since it was listed. */
    case Skip;

    /** Every attempt was used: handed back to a human. */
    case Abandoned;
}
