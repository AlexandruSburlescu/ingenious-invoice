<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Commands;

use Modules\Invoices\Application\Ports\TransactionManagerInterface;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Psr\Log\LoggerInterface;

/**
 * Reacts to "the provider delivered it".
 *
 * Webhooks are retried, replayed and reordered, and a provider retries for as
 * long as it gets an error back. So every state we can do nothing about is
 * logged and acknowledged (never thrown); only genuine infrastructure failures
 * (database down) propagate, because a retry can actually fix those.
 */
final readonly class MarkInvoiceDeliveredHandler
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private TransactionManagerInterface $transactions,
        private LoggerInterface $logger,
    ) {}

    public function handle(MarkInvoiceDeliveredCommand $command): DeliveryOutcome
    {
        try {
            $id = InvoiceId::fromString($command->invoiceId);
        } catch (InvalidInvoiceData) {
            // Not an id we could ever have issued (e.g. the nil UUID). Retrying cannot help.
            $this->logger->info('Delivery confirmation with an invalid invoice reference ignored.', [
                'invoice_id' => $command->invoiceId,
                'outcome' => DeliveryOutcome::UnknownInvoice->value,
            ]);

            return DeliveryOutcome::UnknownInvoice;
        }

        $outcome = $this->transactions->transactional(function () use ($id): DeliveryOutcome {
            $invoice = $this->invoices->findForUpdate($id);

            if ($invoice === null) {
                return DeliveryOutcome::UnknownInvoice;
            }

            return match ($invoice->status()) {
                StatusEnum::SentToClient => DeliveryOutcome::AlreadySentToClient,
                StatusEnum::Draft => DeliveryOutcome::NotSending,
                StatusEnum::Sending => (function () use ($invoice): DeliveryOutcome {
                    $invoice->markSentToClient();
                    $this->invoices->save($invoice);

                    return DeliveryOutcome::MarkedSentToClient;
                })(),
            };
        });

        $context = ['invoice_id' => $id->value, 'outcome' => $outcome->value];

        match ($outcome) {
            DeliveryOutcome::MarkedSentToClient => $this->logger->info('Invoice delivered to client.', $context),
            DeliveryOutcome::AlreadySentToClient => $this->logger->info('Duplicate delivery confirmation ignored.', $context),
            // The Notifications module is shared, so the reference may belong to another module.
            DeliveryOutcome::UnknownInvoice => $this->logger->info('Delivery confirmation for an unknown invoice ignored.', $context),
            // Reachable when every send attempt went unconfirmed and the invoice was handed back
            // to a human, then the provider delivered after all (the customer has the email while
            // we show draft), or for an invoice that was never sent. Needs a human: a warning.
            DeliveryOutcome::NotSending => $this->logger->warning('Delivery confirmed for an invoice that is not sending; ignored.', $context),
        };

        return $outcome;
    }
}
