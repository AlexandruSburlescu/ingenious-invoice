<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Invoices\Infrastructure\Support\LaravelTransactionManager;
use RuntimeException;
use Tests\TestCase;

final class LaravelTransactionManagerTest extends TestCase
{
    private function insertInvoice(string $id): void
    {
        DB::table('invoices')->insert([
            'id' => $id, 'customer_name' => 'X', 'customer_email' => 'x@example.com', 'status' => 'draft',
        ]);
    }

    public function testCommitsAndReturnsTheCallbackResult(): void
    {
        $result = (new LaravelTransactionManager(DB::connection()))->transactional(function (): string {
            $this->insertInvoice('9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b');

            return 'done';
        });

        self::assertSame('done', $result);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function testRollsBackAndRethrowsOnFailure(): void
    {
        try {
            (new LaravelTransactionManager(DB::connection()))->transactional(function (): void {
                $this->insertInvoice('9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b');

                throw new RuntimeException('boom');
            });
            self::fail('Expected the exception to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
            $this->assertDatabaseCount('invoices', 0);
        }
    }
}
