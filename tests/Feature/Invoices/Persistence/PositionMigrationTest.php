<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Our only schema change must be reversible and safe for rows that already exist.
 */
final class PositionMigrationTest extends TestCase
{
    private const string MIGRATION = 'database/migrations/2026_12_18_100000_add_position_to_invoice_product_lines_table.php';

    public function testRollsBackAndExistingLinesGetPositionZeroWhenReapplied(): void
    {
        self::assertTrue(Schema::hasColumn('invoice_product_lines', 'position'));

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        self::assertFalse(Schema::hasColumn('invoice_product_lines', 'position'));

        // A line written before the migration existed.
        DB::table('invoices')->insert([
            'id' => '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b', 'customer_name' => 'X',
            'customer_email' => 'x@example.com', 'status' => 'draft',
        ]);
        DB::table('invoice_product_lines')->insert([
            'id' => '1c2d3e4f-5a6b-4c7d-8e9f-0a1b2c3d4e5f', 'invoice_id' => '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b',
            'name' => 'Old line', 'quantity' => 1, 'unit_price' => 1,
        ]);

        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();

        self::assertTrue(Schema::hasColumn('invoice_product_lines', 'position'));
        self::assertSame(0, (int) DB::table('invoice_product_lines')->value('position'));
    }

    public function testTheForeignKeyStillProtectsLinesAfterARollbackAndReapply(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();

        $this->expectException(QueryException::class);

        DB::table('invoice_product_lines')->insert([
            'id' => '1c2d3e4f-5a6b-4c7d-8e9f-0a1b2c3d4e5f', 'invoice_id' => '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b',
            'position' => 0, 'name' => 'Orphan', 'quantity' => 1, 'unit_price' => 1,
        ]);
    }
}
