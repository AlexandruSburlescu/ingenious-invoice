<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use InvalidArgumentException;

final readonly class RetryStuckSendingInvoicesCommand
{
    /**
     * @param  int  $retryAfterSeconds  wait since the last attempt before trying again
     *                                  (covers both a failed hand-over and a confirmation that never came)
     */
    public function __construct(
        public int $retryAfterSeconds = 900,
        public int $limit = 100,
    ) {
        if ($retryAfterSeconds < 1) {
            throw new InvalidArgumentException('retryAfterSeconds must be at least 1.');
        }

        if ($limit < 1) {
            throw new InvalidArgumentException('limit must be at least 1.');
        }
    }
}
