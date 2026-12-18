<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use Modules\Invoices\Application\Ports\ClockInterface;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Send workflow:
 *
 *  1. In a short transaction: lock the row. If a send already started, stop here
 *     and report the current state (idempotent: simultaneous or repeated calls
 *     email the customer once). Otherwise move draft -> sending and commit.
 *  2. After the commit, outside any transaction: hand the email to the notifier.
 *     No database lock is held while waiting on the provider.
 *  3. If the provider fails, the invoice simply stays "sending": the send was
 *     accepted, and RetryStuckSendingInvoicesHandler owns delivery from here.
 */
final readonly class SendInvoiceHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private InvoiceNotifierInterface $notifier,
        private TransactionManagerInterface $transactions,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws InvoiceNotFound
     * @throws InvoiceNotReadyToSend
     */
    public function handle(SendInvoiceCommand $command): SendResult
    {
        $id = InvoiceId::fromString($command->invoiceId);

        $started = $this->transactions->transactional(function () use ($id): ?Invoice {
            $invoice = $this->invoices->findForUpdate($id) ?? throw InvoiceNotFound::withId($id);

            if ($invoice->isSendingOrSent()) {
                return null;
            }

            $invoice->markSending($this->clock->now());
            $this->invoices->save($invoice);

            return $invoice;
        });

        if ($started === null) {
            $this->logger->info('Repeated send ignored: a send already started.', ['invoice_id' => $id->value]);

            return new SendResult($this->current($id), newlySent: false);
        }

        try {
            $this->notifier->notifyInvoiceSent($started);
            $this->logger->info('Invoice handed over for delivery.', ['invoice_id' => $id->value]);
        } catch (Throwable $exception) {
            // Not the caller's problem: the send is accepted and will be retried.
            $this->logger->warning('Invoice hand-over failed; it stays sending and will be retried.', [
                'invoice_id' => $id->value,
                'exception' => $exception,
            ]);
        }

        return new SendResult($this->current($id), newlySent: true);
    }

    /**
     * Re-read: a delivery webhook may already have moved it on.
     */
    private function current(InvoiceId $id): InvoiceView
    {
        return InvoiceView::fromInvoice($this->invoices->find($id) ?? throw InvoiceNotFound::withId($id));
    }
}
