<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\EloquentInvoiceRepository;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\ProductLineModel;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;
use Tests\TestCase;
use ValueError;

/**
 * Integration: the real repository against a real (SQLite) database.
 */
final class EloquentInvoiceRepositoryTest extends TestCase
{
    private EloquentInvoiceRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new EloquentInvoiceRepository(DB::connection());
    }

    protected function tearDown(): void
    {
        ProductLineModel::flushEventListeners();
        parent::tearDown();
    }

    // ---- round trips -------------------------------------------------------

    public function testRoundTripsAnInvoiceExactly(): void
    {
        $invoice = InvoiceMother::draft([['Widget', 2, 1500], ['Gadget', 1, 999]]);

        $this->repository->save($invoice);
        $loaded = $this->repository->find($invoice->id());

        self::assertNotNull($loaded);
        self::assertTrue($invoice->id()->equals($loaded->id()));
        self::assertSame(StatusEnum::Draft, $loaded->status());
        self::assertSame('Jane Doe', $loaded->customerName()->value);
        self::assertSame('jane@example.com', $loaded->customerEmail()->value);
        self::assertSame($this->linesOf($invoice), $this->linesOf($loaded));
        self::assertSame(3999, $loaded->totalPrice());
    }

    public function testRoundTripsAnEmptyDraft(): void
    {
        $invoice = InvoiceMother::empty();
        $this->repository->save($invoice);

        self::assertSame([], $this->repository->find($invoice->id())->productLines());
    }

    public function testRoundTripsInternationalText(): void
    {
        $invoice = Invoice::create(
            InvoiceId::generate(),
            new CustomerName('Ștefan Țăran'),
            new CustomerEmail('ștefan@țară.ro'),
            [ProductLine::create('Mașină de cusut', 1, 100)],
        );
        $this->repository->save($invoice);

        $loaded = $this->repository->find($invoice->id());
        self::assertSame('Ștefan Țăran', $loaded->customerName()->value);
        self::assertSame('ștefan@țară.ro', $loaded->customerEmail()->value);
        self::assertSame('Mașină de cusut', $loaded->productLines()[0]->name);
    }

    public function testLinesComeBackInTheOrderTheyWereSaved(): void
    {
        $names = ['zeta', 'alpha', 'mu', 'beta', 'omega', 'delta', 'kappa', 'gamma'];
        $invoice = InvoiceMother::draft(array_map(static fn (string $n): array => [$n, 1, 1], $names));

        $this->repository->save($invoice);

        self::assertSame($names, array_map(
            static fn (ProductLine $l): string => $l->name,
            $this->repository->find($invoice->id())->productLines(),
        ));
    }

    #[DataProvider('invoicesInEveryStatus')]
    public function testEveryStatusRoundTrips(Invoice $invoice, StatusEnum $expected): void
    {
        $this->repository->save($invoice);

        self::assertSame($expected, $this->repository->find($invoice->id())->status());
    }

    /** @return iterable<string, array{Invoice, StatusEnum}> */
    public static function invoicesInEveryStatus(): iterable
    {
        yield 'draft' => [InvoiceMother::draft(), StatusEnum::Draft];
        yield 'sending' => [InvoiceMother::sending(), StatusEnum::Sending];
        yield 'sent-to-client' => [InvoiceMother::sentToClient(), StatusEnum::SentToClient];
    }

    public function testSendAttemptsRoundTrip(): void
    {
        $invoice = InvoiceMother::sending(InvoiceMother::at('2026-05-05 10:00:00'));
        $invoice->recordSendAttempt(InvoiceMother::at('2026-05-05 10:15:00'));
        $this->repository->save($invoice);

        $loaded = $this->repository->find($invoice->id());

        self::assertSame(2, $loaded->sendAttempts());
        self::assertEquals(InvoiceMother::at('2026-05-05 10:15:00'), $loaded->lastSendAttemptAt());
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id()->value, 'send_attempts' => 2, 'last_send_attempt_at' => '2026-05-05 10:15:00',
        ]);
    }

    public function testAttemptTimesAreStoredInUtcWhateverTheirTimezone(): void
    {
        $invoice = InvoiceMother::sending(new DateTimeImmutable('2026-05-05 13:00:00', new DateTimeZone('Europe/Bucharest')));
        $this->repository->save($invoice);

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id()->value, 'last_send_attempt_at' => '2026-05-05 10:00:00']);
        self::assertEquals(InvoiceMother::at('2026-05-05 10:00:00'), $this->repository->find($invoice->id())->lastSendAttemptAt());
    }

    public function testFindsOnlyInvoicesStuckInSendingOldestFirst(): void
    {
        $old = InvoiceMother::sending(InvoiceMother::at('2026-01-01 09:00:00'));
        $older = InvoiceMother::sending(InvoiceMother::at('2026-01-01 08:00:00'));
        $recent = InvoiceMother::sending(InvoiceMother::at('2026-01-01 11:59:00'));
        $exactlyAtCutoff = InvoiceMother::sending(InvoiceMother::at('2026-01-01 11:00:00'));

        foreach ([$old, $older, $recent, $exactlyAtCutoff, InvoiceMother::draft(), InvoiceMother::sentToClient()] as $invoice) {
            $this->repository->save($invoice);
        }

        $ids = $this->repository->findIdsStuckInSending(InvoiceMother::at('2026-01-01 11:00:00'), 10);

        self::assertSame([$older->id()->value, $old->id()->value], array_map(static fn (InvoiceId $id): string => $id->value, $ids));
        self::assertCount(1, $this->repository->findIdsStuckInSending(InvoiceMother::at('2026-01-01 11:00:00'), 1));
    }

    public function testStatusIsStoredAsTheReadmeValue(): void
    {
        $invoice = InvoiceMother::sentToClient();
        $this->repository->save($invoice);

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id()->value, 'status' => 'sent-to-client']);
    }

    public function testUppercaseIdFindsTheInvoice(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);

        self::assertNotNull($this->repository->find(InvoiceId::fromString(strtoupper($invoice->id()->value))));
    }

    // ---- saving again ------------------------------------------------------

    public function testSavingAgainUpdatesStatusAndKeepsLineIds(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);
        $lineIds = $this->lineIdsInDatabase($invoice);

        $invoice->markSending(InvoiceMother::at());
        $this->repository->save($invoice);
        $this->repository->save($invoice);

        self::assertSame(StatusEnum::Sending, $this->repository->find($invoice->id())->status());
        self::assertSame($lineIds, $this->lineIdsInDatabase($invoice));
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_product_lines', 2);
    }

    public function testUnchangedLinesAreNotRewritten(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);
        $invoice->markSending(InvoiceMother::at());

        $lineWrites = 0;
        DB::listen(static function ($query) use (&$lineWrites): void {
            if (preg_match('/^(insert|update|delete).*invoice_product_lines/i', $query->sql) === 1) {
                $lineWrites++;
            }
        });

        $this->repository->save($invoice);

        // Only the "delete lines that were removed" statement runs, and it removes nothing.
        self::assertSame(1, $lineWrites);
        $this->assertDatabaseCount('invoice_product_lines', 2);
    }

    public function testLinesRemovedFromTheAggregateAreDeleted(): void
    {
        $invoice = InvoiceMother::draft([['A', 1, 1], ['B', 1, 1]]);
        $this->repository->save($invoice);
        $kept = $invoice->productLines()[1];

        $this->repository->save(Invoice::reconstitute(
            $invoice->id(), $invoice->customerName(), $invoice->customerEmail(), $invoice->status(), [$kept],
        ));

        self::assertSame(['B'], array_map(static fn (ProductLine $l): string => $l->name, $this->repository->find($invoice->id())->productLines()));
        $this->assertDatabaseCount('invoice_product_lines', 1);
    }

    public function testANewLineIsAddedToAnExistingInvoice(): void
    {
        $invoice = InvoiceMother::draft([['A', 1, 1], ['B', 1, 1]]);
        $this->repository->save($invoice);
        $originalIds = $this->lineIdsInDatabase($invoice);

        $this->repository->save(Invoice::reconstitute(
            $invoice->id(), $invoice->customerName(), $invoice->customerEmail(), $invoice->status(),
            [...$invoice->productLines(), ProductLine::create('C', 1, 1)],
        ));

        $loaded = $this->repository->find($invoice->id());
        self::assertSame(['A', 'B', 'C'], array_map(static fn (ProductLine $l): string => $l->name, $loaded->productLines()));
        self::assertSame($originalIds, array_slice($this->lineIdsInDatabase($invoice), 0, 2));
    }

    public function testRemovingAMiddleLineKeepsTheOthersInOrderAndRenumbersThem(): void
    {
        $invoice = InvoiceMother::draft([['A', 1, 1], ['B', 1, 1], ['C', 1, 1]]);
        $this->repository->save($invoice);
        [$a, , $c] = $invoice->productLines();

        $this->repository->save(Invoice::reconstitute(
            $invoice->id(), $invoice->customerName(), $invoice->customerEmail(), $invoice->status(), [$a, $c],
        ));

        self::assertSame(['A', 'C'], array_map(static fn (ProductLine $l): string => $l->name, $this->repository->find($invoice->id())->productLines()));
        self::assertSame([0, 1], DB::table('invoice_product_lines')->where('invoice_id', $invoice->id()->value)->orderBy('position')->pluck('position')->map(static fn ($p): int => (int) $p)->all());
    }

    public function testAnOuterTransactionThatFailsUndoesTheSave(): void
    {
        // save() opens its own (inner) transaction; the outer failure must still win.
        $invoice = InvoiceMother::draft();

        try {
            DB::transaction(function () use ($invoice): void {
                $this->repository->save($invoice);

                throw new RuntimeException('Failure after the save.');
            });
            self::fail('Expected the exception to propagate.');
        } catch (RuntimeException) {
            self::assertNull($this->repository->find($invoice->id()));
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('invoice_product_lines', 0);
        }
    }

    public function testAStatusChangeRefreshesUpdatedAtButNotCreatedAt(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);
        $before = DB::table('invoices')->where('id', $invoice->id()->value)->first();
        $lineBefore = DB::table('invoice_product_lines')->where('invoice_id', $invoice->id()->value)->orderBy('position')->first();

        $this->travel(5)->minutes();
        $invoice->markSending(InvoiceMother::at());
        $this->repository->save($invoice);

        $after = DB::table('invoices')->where('id', $invoice->id()->value)->first();
        $lineAfter = DB::table('invoice_product_lines')->where('invoice_id', $invoice->id()->value)->orderBy('position')->first();
        self::assertNotNull($before->created_at);
        self::assertSame($before->created_at, $after->created_at);
        self::assertNotSame($before->updated_at, $after->updated_at);
        self::assertSame($lineBefore->updated_at, $lineAfter->updated_at, 'Unchanged lines must not be rewritten.');
    }

    public function testSavingIsAllOrNothing(): void
    {
        $invoice = InvoiceMother::draft([['A', 1, 1], ['B', 1, 1]]);
        $inserted = 0;
        ProductLineModel::creating(static function () use (&$inserted): void {
            if (++$inserted === 2) {
                throw new RuntimeException('Simulated failure on the second line.');
            }
        });

        try {
            $this->repository->save($invoice);
            self::fail('Expected the save to fail.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('invoice_product_lines', 0);
        }
    }

    public function testOtherInvoicesLinesAreNeverTouched(): void
    {
        $a = InvoiceMother::draft([['A1', 1, 1]]);
        $b = InvoiceMother::draft([['B1', 1, 1], ['B2', 1, 1]]);
        $this->repository->save($a);
        $this->repository->save($b);

        $a->markSending(InvoiceMother::at());
        $this->repository->save($a);

        self::assertCount(2, $this->repository->find($b->id())->productLines());
    }

    // ---- reading -----------------------------------------------------------

    public function testUnknownIdsAreNull(): void
    {
        self::assertNull($this->repository->find(InvoiceId::generate()));
        self::assertNull(DB::transaction(fn () => $this->repository->findForUpdate(InvoiceId::generate())));
    }

    public function testLoadingAnInvoiceTakesTwoQueriesWhateverTheNumberOfLines(): void
    {
        $invoice = InvoiceMother::draft(array_map(static fn (int $i): array => ["Line {$i}", 1, 1], range(1, 20)));
        $this->repository->save($invoice);
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        DB::transaction(fn () => $this->repository->findForUpdate($invoice->id()));
        $afterLocked = $queries;
        $this->repository->find($invoice->id());

        self::assertSame(2, $afterLocked, 'One for the invoice, one for all its lines.');
        self::assertSame(4, $queries);
    }

    public function testFindForUpdateLoadsTheFullAggregate(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);

        $loaded = DB::transaction(fn () => $this->repository->findForUpdate($invoice->id()));

        self::assertSame($this->linesOf($invoice), $this->linesOf($loaded));
    }

    // ---- corrupt rows fail loudly -----------------------------------------

    public function testAnUnknownStatusInTheDatabaseFailsToLoad(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);
        DB::table('invoices')->where('id', $invoice->id()->value)->update(['status' => 'paid']);

        $this->expectException(ValueError::class);

        $this->repository->find($invoice->id());
    }

    public function testASendingInvoiceWithoutLinesInTheDatabaseFailsToLoad(): void
    {
        $invoice = InvoiceMother::sending();
        $this->repository->save($invoice);
        DB::table('invoice_product_lines')->where('invoice_id', $invoice->id()->value)->delete();

        $this->expectException(InvalidInvoiceData::class);

        $this->repository->find($invoice->id());
    }

    #[DataProvider('corruptRows')]
    public function testCorruptRowsFailToLoad(string $table, string $column, string|int $value): void
    {
        $invoice = InvoiceMother::draft([['Widget', 1, 100]]);
        $this->repository->save($invoice);
        DB::table($table)
            ->where($table === 'invoices' ? 'id' : 'invoice_id', $invoice->id()->value)
            ->update([$column => $value]);

        $this->expectException(InvalidInvoiceData::class);

        $this->repository->find($invoice->id());
    }

    /** @return iterable<string, array{string, string, string|int}> */
    public static function corruptRows(): iterable
    {
        yield 'invalid customer email' => ['invoices', 'customer_email', 'not-an-email'];
        yield 'blank customer name' => ['invoices', 'customer_name', '   '];
        yield 'blank line name' => ['invoice_product_lines', 'name', ' '];
        yield 'zero quantity' => ['invoice_product_lines', 'quantity', 0];
        yield 'negative unit price' => ['invoice_product_lines', 'unit_price', -5];
        yield 'line id not a uuid' => ['invoice_product_lines', 'id', 'not-a-uuid'];
    }

    /** @return list<array{string, string, int, int}> */
    private function linesOf(Invoice $invoice): array
    {
        return array_map(
            static fn (ProductLine $l): array => [$l->id->value, $l->name, $l->quantity->value, $l->unitPrice->value],
            $invoice->productLines(),
        );
    }

    /** @return list<string> */
    private function lineIdsInDatabase(Invoice $invoice): array
    {
        return DB::table('invoice_product_lines')
            ->where('invoice_id', $invoice->id()->value)
            ->orderBy('position')
            ->pluck('id')
            ->all();
    }
}
