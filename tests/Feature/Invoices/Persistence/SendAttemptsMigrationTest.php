<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SendAttemptsMigrationTest extends TestCase
{
    private const string MIGRATION = 'database/migrations/2026_12_18_110000_add_send_attempts_to_invoices_table.php';

    public function testRollsBackAndExistingInvoicesStartWithNoAttempts(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        self::assertFalse(Schema::hasColumn('invoices', 'send_attempts'));
        self::assertFalse(Schema::hasColumn('invoices', 'last_send_attempt_at'));

        DB::table('invoices')->insert([
            'id' => '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b', 'customer_name' => 'X',
            'customer_email' => 'x@example.com', 'status' => 'draft',
        ]);

        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();

        $row = DB::table('invoices')->first();
        self::assertSame(0, (int) $row->send_attempts);
        self::assertNull($row->last_send_attempt_at);
    }
}
