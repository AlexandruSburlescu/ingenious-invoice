<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

final readonly class RetryReport
{
    public function __construct(
        public int $retried = 0,
        public int $failed = 0,
        public int $abandoned = 0,
        public int $skipped = 0,
    ) {}
}
