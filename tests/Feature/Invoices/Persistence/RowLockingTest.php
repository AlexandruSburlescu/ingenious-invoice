<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Persistence;

use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Infrastructure\Persistence\Eloquent\EloquentInvoiceRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SQLite (used locally and in tests) has no row locks, so the lock cannot be
 * observed by running queries. Instead the repository runs in "pretend" mode
 * on a connection that renders SQL with the MySQL or PostgreSQL query
 * grammar: the exact statements are recorded, and no server is needed.
 */
final class RowLockingTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function sqlFor(string $connection, callable $call): array
    {
        $name = "lock_probe_{$connection}";
        // Its own in-memory SQLite connection: only the grammar matters, whatever DB the suite runs on.
        config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        $db = DB::connection($name);
        $db->setQueryGrammar(match ($connection) {
            'mysql' => new MySqlGrammar($db),
            'pgsql' => new PostgresGrammar($db),
            'sqlite' => new SQLiteGrammar($db),
        });

        $repository = new EloquentInvoiceRepository($db);

        return array_map(
            static fn (array $q): string => strtolower($q['query']),
            $db->pretend(static fn () => $call($repository)),
        );
    }

    #[DataProvider('serverDatabases')]
    public function testFindForUpdateLocksTheInvoiceRow(string $connection): void
    {
        $sql = $this->sqlFor($connection, static fn (EloquentInvoiceRepository $r) => $r->findForUpdate(InvoiceId::generate()));

        self::assertNotEmpty($sql);
        self::assertStringContainsString('from', $sql[0]);
        self::assertStringContainsString('invoices', $sql[0]);
        self::assertStringEndsWith('for update', $sql[0]);
    }

    #[DataProvider('serverDatabases')]
    public function testPlainFindDoesNotLock(string $connection): void
    {
        $sql = $this->sqlFor($connection, static fn (EloquentInvoiceRepository $r) => $r->find(InvoiceId::generate()));

        foreach ($sql as $statement) {
            self::assertStringNotContainsString('for update', $statement);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function serverDatabases(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'postgresql' => ['pgsql'];
    }

    public function testSqliteDropsTheLockClause(): void
    {
        // Documents the caveat: on SQLite the same call produces no FOR UPDATE.
        $sql = $this->sqlFor('sqlite', static fn (EloquentInvoiceRepository $r) => $r->findForUpdate(InvoiceId::generate()));

        self::assertStringNotContainsString('for update', $sql[0]);
    }
}
