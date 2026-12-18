<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Ports;

interface TransactionManagerInterface
{
    /**
     * Runs $callback in a transaction: commits on return, rolls back and rethrows on exception.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function transactional(callable $callback): mixed;
}
