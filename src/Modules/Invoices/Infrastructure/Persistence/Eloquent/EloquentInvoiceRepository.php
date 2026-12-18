<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence\Eloquent;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\ProductLineId;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use UnexpectedValueException;

/**
 * Maps the Invoice aggregate to two tables and back. Every row is rebuilt
 * through the domain's value objects, so a corrupt row fails loudly on load.
 */
final readonly class EloquentInvoiceRepository implements InvoiceRepositoryInterface
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function find(InvoiceId $id): ?Invoice
    {
        $model = $this->invoices()->with('productLines')->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    /**
     * SELECT ... FOR UPDATE on MySQL/PostgreSQL. SQLite has no row locks and
     * drops the clause, but it serialises writers on the whole database file.
     */
    public function findForUpdate(InvoiceId $id): ?Invoice
    {
        // The lock applies to the invoice row; its lines are read in a second, unlocked query
        // and are protected by the invoice lock (lines only change through their invoice).
        $model = $this->invoices()->with('productLines')->lockForUpdate()->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(Invoice $invoice): void
    {
        $this->connection->transaction(function () use ($invoice): void {
            $model = $this->invoices()->find($invoice->id()->value)
                ?? (new InvoiceModel)->setConnection($this->connection->getName())->forceFill(['id' => $invoice->id()->value]);

            $model->fill([
                'customer_name' => $invoice->customerName()->value,
                'customer_email' => $invoice->customerEmail()->value,
                'status' => $invoice->status()->value,
                'send_attempts' => $invoice->sendAttempts(),
                'last_send_attempt_at' => $invoice->lastSendAttemptAt()?->setTimezone(new DateTimeZone('UTC')),
            ])->save();

            $this->syncProductLines($invoice);
        });
    }

    public function findIdsStuckInSending(DateTimeImmutable $lastAttemptBefore, int $limit): array
    {
        return array_values($this->invoices()
            ->where('status', StatusEnum::Sending->value)
            ->where('last_send_attempt_at', '<', $lastAttemptBefore->setTimezone(new DateTimeZone('UTC')))
            ->orderBy('last_send_attempt_at')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $id): InvoiceId => InvoiceId::fromString(
                is_string($id) ? $id : throw new UnexpectedValueException('Invoice id column is not a string.'),
            ))
            ->all());
    }

    /**
     * Updates lines that exist, inserts new ones, deletes removed ones.
     * Line ids stay stable and untouched rows are not rewritten.
     */
    private function syncProductLines(Invoice $invoice): void
    {
        $lines = ProductLineModel::on($this->connection->getName());
        $keep = array_map(static fn (ProductLine $line): string => $line->id->value, $invoice->productLines());

        $lines->clone()
            ->where('invoice_id', $invoice->id()->value)
            ->whereNotIn('id', $keep)
            ->delete();

        foreach ($invoice->productLines() as $position => $line) {
            $lines->clone()->updateOrCreate(
                ['id' => $line->id->value],
                [
                    'invoice_id' => $invoice->id()->value,
                    'position' => $position,
                    'name' => $line->name,
                    'quantity' => $line->quantity->value,
                    'unit_price' => $line->unitPrice->value,
                ],
            );
        }
    }

    /**
     * @return Builder<InvoiceModel>
     */
    private function invoices(): Builder
    {
        return InvoiceModel::on($this->connection->getName());
    }

    private function toDomain(InvoiceModel $model): Invoice
    {
        return Invoice::reconstitute(
            InvoiceId::fromString($model->id),
            new CustomerName($model->customer_name),
            new CustomerEmail($model->customer_email),
            StatusEnum::from($model->status),
            $model->productLines
                ->map(static fn (ProductLineModel $line): ProductLine => new ProductLine(
                    ProductLineId::fromString($line->id),
                    $line->name,
                    new Quantity($line->quantity),
                    new UnitPrice($line->unit_price),
                ))
                ->values()
                ->all(),
            $model->send_attempts,
            $model->last_send_attempt_at?->toDateTimeImmutable(),
        );
    }
}
