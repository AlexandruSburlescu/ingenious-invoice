<?php

declare(strict_types=1);

namespace Tests\Support\Invoices;

use Closure;
use Modules\Notifications\Infrastructure\Drivers\DriverInterface;

/**
 * Replaces only the lowest piece of their Notifications module (the email
 * driver), so everything above it - our adapter, their facade - runs for real.
 */
final class SpyNotificationDriver implements DriverInterface
{
    /** @var list<array{toEmail: string, subject: string, message: string, reference: string}> */
    public array $sent = [];

    /** Runs after recording, e.g. to simulate a provider that calls the webhook immediately. */
    public ?Closure $afterSend = null;

    public function send(string $toEmail, string $subject, string $message, string $reference): void
    {
        $this->sent[] = compact('toEmail', 'subject', 'message', 'reference');

        if ($this->afterSend !== null) {
            ($this->afterSend)($reference);
        }
    }
}
