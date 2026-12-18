<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Notifications;

use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;

/**
 * Anti-corruption layer: the only Invoices class that knows the Notifications API.
 */
final readonly class NotificationFacadeInvoiceNotifier implements InvoiceNotifierInterface
{
    public function __construct(
        private NotificationFacadeInterface $notifications,
    ) {}

    public function notifyInvoiceSent(Invoice $invoice): void
    {
        $lines = array_map(
            static fn (ProductLine $line): string => sprintf(
                '- %s: %d x %d = %d',
                self::singleLine($line->name),
                $line->quantity->value,
                $line->unitPrice->value,
                $line->totalUnitPrice(),
            ),
            $invoice->productLines(),
        );

        $this->notifications->notify(new NotifyData(
            resourceId: $invoice->id()->toUuid(),
            toEmail: $invoice->customerEmail()->value,
            subject: "Invoice {$invoice->id()}",
            message: implode("\n", [
                'Dear '.self::singleLine($invoice->customerName()->value).',',
                '',
                'Please find your invoice below.',
                '',
                ...$lines,
                '',
                "Total: {$invoice->totalPrice()}",
            ]),
        ));
    }

    /**
     * Names are free text: a line break inside one would break the email's layout.
     */
    private static function singleLine(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', $text);
    }
}
