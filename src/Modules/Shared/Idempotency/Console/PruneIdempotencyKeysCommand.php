<?php

declare(strict_types=1);

namespace Modules\Shared\Idempotency\Console;

use Illuminate\Console\Command;
use Modules\Shared\Idempotency\IdempotencyKeyStore;

final class PruneIdempotencyKeysCommand extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete idempotency keys older than '.IdempotencyKeyStore::TTL_HOURS.' hours.';

    public function handle(IdempotencyKeyStore $store): int
    {
        $this->info("Pruned {$store->pruneExpired()} expired idempotency key(s).");

        return self::SUCCESS;
    }
}
