<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use DateInterval;
use DateTimeImmutable;
use Modules\Invoices\Application\Ports\ClockInterface;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Owns delivery for invoices stuck in "sending": the provider failed, the
 * process died between committing "sending" and calling the provider, or the
 * delivery confirmation never arrived. The invoice row in "sending" is the
 * outbox entry, so no separate outbox table is needed.
 *
 * Each attempt is claimed under a row lock (attempt counted and time bumped,
 * then committed) before the provider is called outside any transaction, so
 * overlapping runs can never email the same invoice twice for one attempt.
 *
 * Delivery is at-least-once; the invoice id is the provider reference, which
 * lets the provider drop duplicates.
 */
final readonly class RetryStuckSendingInvoicesHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private InvoiceNotifierInterface $notifier,
        private TransactionManagerInterface $transactions,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function handle(RetryStuckSendingInvoicesCommand $command): RetryReport
    {
        $now = $this->clock->now();
        $cutoff = $now->sub(new DateInterval("PT{$command->retryAfterSeconds}S"));
        $retried = $failed = $abandoned = $skipped = 0;

        foreach ($this->invoices->findIdsStuckInSending($cutoff, $command->limit) as $id) {
            try {
                $claimed = $this->claim($id, $cutoff, $now);
            } catch (Throwable $exception) {
                $failed++;
                $this->logger->error('Could not claim an invoice stuck in sending; will try again next run.', [
                    'invoice_id' => $id->value,
                    'exception' => $exception,
                ]);

                continue;
            }

            if ($claimed === RetryClaim::Skip) {
                $skipped++;

                continue;
            }

            if ($claimed === RetryClaim::Abandoned) {
                $abandoned++;
                $this->logger->critical('Invoice was never confirmed after every send attempt; back to draft for a human.', [
                    'invoice_id' => $id->value,
                    'attempts' => Invoice::MAX_SEND_ATTEMPTS,
                ]);

                continue;
            }

            try {
                $this->notifier->notifyInvoiceSent($claimed);
                $retried++;
                $this->logger->info('Re-sent invoice stuck in sending.', [
                    'invoice_id' => $id->value,
                    'attempt' => $claimed->sendAttempts(),
                ]);
            } catch (Throwable $exception) {
                $failed++;
                $this->logger->error('Re-sending invoice failed; will try again next run.', [
                    'invoice_id' => $id->value,
                    'attempt' => $claimed->sendAttempts(),
                    'exception' => $exception,
                ]);
            }
        }

        return new RetryReport($retried, $failed, $abandoned, $skipped);
    }

    /**
     * Under a lock, re-checks the invoice (it may have been delivered or claimed
     * since it was listed) and records the next attempt, or abandons it when
     * every attempt is used.
     *
     * @return Invoice|RetryClaim the claimed invoice to re-send, or why there is nothing to send
     */
    private function claim(InvoiceId $id, DateTimeImmutable $cutoff, DateTimeImmutable $now): Invoice|RetryClaim
    {
        return $this->transactions->transactional(function () use ($id, $cutoff, $now): Invoice|RetryClaim {
            $invoice = $this->invoices->findForUpdate($id);

            if (
                $invoice?->status() !== StatusEnum::Sending
                || $invoice->lastSendAttemptAt() === null
                || $invoice->lastSendAttemptAt() >= $cutoff
            ) {
                return RetryClaim::Skip;
            }

            if (! $invoice->hasSendAttemptsLeft()) {
                $invoice->abandonSending();
                $this->invoices->save($invoice);

                return RetryClaim::Abandoned;
            }

            $invoice->recordSendAttempt($now);
            $this->invoices->save($invoice);

            return $invoice;
        });
    }
}
