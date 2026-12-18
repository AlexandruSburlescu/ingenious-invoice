<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;
use Throwable;

/**
 * Stands in for the Notifications module at its public API, for feature tests.
 */
final class SpyNotificationFacade implements NotificationFacadeInterface
{
    /** @var list<NotifyData> */
    public array $sent = [];

    public ?Throwable $failWith = null;

    public function notify(NotifyData $data): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        $this->sent[] = $data;
    }
}
