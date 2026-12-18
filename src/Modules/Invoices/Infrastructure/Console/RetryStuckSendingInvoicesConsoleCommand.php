<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Invoices\Application\Commands\RetryStuckSendingInvoicesCommand;
use Modules\Invoices\Application\Commands\RetryStuckSendingInvoicesHandler;

final class RetryStuckSendingInvoicesConsoleCommand extends Command
{
    protected $signature = 'invoices:retry-stuck-sending
        {--retry-after=900 : Seconds since the last attempt before an unconfirmed invoice is sent again}
        {--limit=100 : Maximum invoices per run}';

    protected $description = 'Re-send invoices stuck in "sending" (provider failure, crash, or missing delivery confirmation).';

    public function handle(RetryStuckSendingInvoicesHandler $handler): int
    {
        $retryAfter = filter_var($this->option('retry-after'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if ($retryAfter === false || $retryAfter < 1 || $limit === false || $limit < 1) {
            $this->error('--retry-after and --limit must be positive integers.');

            return self::INVALID;
        }

        $report = $handler->handle(new RetryStuckSendingInvoicesCommand($retryAfter, $limit));

        $this->info("Re-sent: {$report->retried}, failed: {$report->failed}, abandoned: {$report->abandoned}, skipped: {$report->skipped}.");

        return $report->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
