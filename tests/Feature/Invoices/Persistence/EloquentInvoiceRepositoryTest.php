<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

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

        $invoice->markSending();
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
        $invoice->markSending();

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

        $a->markSending();
        $this->repository->save($a);

        self::assertCount(2, $this->repository->find($b->id())->productLines());
    }

    // ---- reading -----------------------------------------------------------

    public function testUnknownIdsAreNull(): void
    {
        self::assertNull($this->repository->find(InvoiceId::generate()));
        self::assertNull(DB::transaction(fn () => $this->repository->findForUpdate(InvoiceId::generate())));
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

    public function testANonPositiveQuantityInTheDatabaseFailsToLoad(): void
    {
        $invoice = InvoiceMother::draft();
        $this->repository->save($invoice);
        DB::table('invoice_product_lines')->where('invoice_id', $invoice->id()->value)->update(['quantity' => 0]);

        $this->expectException(InvalidInvoiceData::class);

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
