<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Idempotency;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class IdempotencyMigrationTest extends TestCase
{
    private const string MIGRATION = 'database/migrations/2026_12_18_120000_create_idempotency_keys_table.php';

    /** @return array<string, mixed> */
    private function row(string $scope, string $key): array
    {
        return [
            'scope' => $scope, 'key_hash' => hash('sha256', $key), 'request_hash' => str_repeat('a', 64), 'status' => 'in_progress',
            'locked_at' => now(), 'expires_at' => now()->addDay(),
        ];
    }

    public function testRollsBackCleanly(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION])->assertSuccessful();
        self::assertFalse(Schema::hasTable('idempotency_keys'));

        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();
        self::assertTrue(Schema::hasTable('idempotency_keys'));
    }

    public function testTheDatabaseItselfRefusesTwoOwnersOfOneKey(): void
    {
        // This unique index is what makes simultaneous requests safe: only one insert can win.
        DB::table('idempotency_keys')->insert($this->row('POST api/invoices', 'k'));
        DB::table('idempotency_keys')->insert($this->row('POST api/other', 'k'));

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('idempotency_keys')->insert($this->row('POST api/invoices', 'k'));
    }
}
