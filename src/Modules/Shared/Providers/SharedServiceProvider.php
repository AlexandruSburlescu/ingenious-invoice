<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Modules\Shared\Idempotency\Console\PruneIdempotencyKeysCommand;
use Modules\Shared\Idempotency\Http\EnsureIdempotency;

/**
 * Cross-cutting HTTP building blocks any module can opt into by middleware alias,
 * without depending on each other.
 */
final class SharedServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->aliasMiddleware('idempotent', EnsureIdempotency::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneIdempotencyKeysCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('idempotency:prune')->daily()->onOneServer();
        });
    }
}
