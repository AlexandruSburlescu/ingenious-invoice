<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Support;

use Illuminate\Database\ConnectionInterface;
use Modules\Invoices\Application\Ports\TransactionManagerInterface;

final readonly class LaravelTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function transactional(callable $callback): mixed
    {
        return $this->connection->transaction(static fn (): mixed => $callback());
    }
}
