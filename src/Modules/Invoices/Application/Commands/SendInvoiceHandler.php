<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Application\Views\InvoiceView;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Exceptions\InvoiceNotReadyToSend;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Psr\Log\LoggerInterface;

/**
 * Send workflow:
 *
 *  1. In a short transaction: lock the row, move draft -> sending, commit.
 *     The lock serialises concurrent sends: the loser sees "sending" and is
 *     rejected, so the customer gets one email.
 *  2. After the commit, outside any transaction: hand the email to the notifier.
 *     No database lock is ever held while waiting on an external provider, and
 *     because "sending" is already committed, a delivery webhook that arrives
 *     immediately finds the invoice in the right state.
 */
final readonly class SendInvoiceHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private InvoiceNotifierInterface $notifier,
        private TransactionManagerInterface $transactions,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws InvoiceNotFound
     * @throws InvalidStatusTransition when not a draft (including a concurrent send)
     * @throws InvoiceNotReadyToSend
     */
    public function handle(SendInvoiceCommand $command): InvoiceView
    {
        $id = InvoiceId::fromString($command->invoiceId);

        $invoice = $this->transactions->transactional(function () use ($id): Invoice {
            $invoice = $this->invoices->findForUpdate($id) ?? throw InvoiceNotFound::withId($id);

            $invoice->markSending();
            $this->invoices->save($invoice);

            return $invoice;
        });

        $this->notifier->notifyInvoiceSent($invoice);

        $this->logger->info('Invoice handed over for delivery.', ['invoice_id' => $id->value]);

        // Re-read: a synchronous delivery webhook may already have moved it on.
        return InvoiceView::fromInvoice($this->invoices->find($id) ?? throw InvoiceNotFound::withId($id));
    }
}
