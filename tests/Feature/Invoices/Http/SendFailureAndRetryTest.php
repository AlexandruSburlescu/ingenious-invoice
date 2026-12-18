<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The whole recovery story through the real stack: HTTP, the artisan command,
 * the scheduler entry, the database and the webhook.
 */
final class SendFailureAndRetryTest extends InvoiceFeatureTestCase
{
    public function testProviderDownAtSendTimeIsAcceptedAndDeliveredByTheRetryJob(): void
    {
        $id = $this->createInvoice();
        $this->notifications->failWith = new RuntimeException('Provider password=secret is down');

        $response = $this->sendInvoice($id)->assertAccepted()->assertJsonPath('data.status', 'sending');
        self::assertStringNotContainsString('secret', (string) $response->getContent());
        self::assertSame([], $this->notifications->sent);

        $this->notifications->failWith = null;
        $this->travel(16)->minutes();
        $this->artisan('invoices:retry-stuck-sending')->expectsOutputToContain('Re-sent: 1')->assertSuccessful();

        self::assertCount(1, $this->notifications->sent);
        $this->deliveryWebhook($id)->assertNoContent();
        self::assertSame('sent-to-client', $this->statusOf($id));
    }

    public function testNothingIsRetriedBeforeFifteenMinutes(): void
    {
        $id = $this->createInvoice();
        $this->sendInvoice($id)->assertAccepted();

        $this->travel(14)->minutes();
        $this->artisan('invoices:retry-stuck-sending')->expectsOutputToContain('Re-sent: 0')->assertSuccessful();

        self::assertCount(1, $this->notifications->sent);
    }

    public function testALostConfirmationIsResentAndTheLateWebhookStillCompletesIt(): void
    {
        $id = $this->createInvoice();
        $this->sendInvoice($id)->assertAccepted();

        $this->travel(16)->minutes();
        $this->artisan('invoices:retry-stuck-sending')->assertSuccessful();
        $this->artisan('invoices:retry-stuck-sending')->assertSuccessful(); // straight away: nothing new

        self::assertCount(2, $this->notifications->sent);
        self::assertSame($id, $this->notifications->sent[1]->resourceId->toString(), 'Same reference, so the provider can de-duplicate.');

        $this->deliveryWebhook($id)->assertNoContent();
        self::assertSame('sent-to-client', $this->statusOf($id));
    }

    public function testAfterEveryAttemptFailsTheInvoiceIsBackInDraftAndCanBeSentAgain(): void
    {
        $id = $this->createInvoice();
        $this->notifications->failWith = new RuntimeException('down');
        $this->sendInvoice($id)->assertAccepted();
        Log::spy();

        for ($run = 0; $run < 5; $run++) {
            $this->travel(16)->minutes();
            $this->artisan('invoices:retry-stuck-sending');
        }

        self::assertSame('draft', $this->statusOf($id));
        Log::shouldHaveReceived('critical')->once();

        $this->notifications->failWith = null;
        $this->sendInvoice($id)->assertAccepted()->assertJsonPath('data.status', 'sending');
        self::assertCount(1, $this->notifications->sent);
    }

    public function testAFailedRetryExitsNonZeroForMonitoring(): void
    {
        $id = $this->createInvoice();
        $this->sendInvoice($id)->assertAccepted();
        $this->notifications->failWith = new RuntimeException('down');

        $this->travel(16)->minutes();
        $this->artisan('invoices:retry-stuck-sending')->expectsOutputToContain('failed: 1')->assertFailed();

        self::assertSame('sending', $this->statusOf($id));
    }

    public function testRejectsInvalidOptions(): void
    {
        $this->artisan('invoices:retry-stuck-sending', ['--retry-after' => 'abc'])
            ->expectsOutputToContain('--retry-after and --limit must be positive integers.')
            ->assertExitCode(2);
        $this->artisan('invoices:retry-stuck-sending', ['--retry-after' => 0])->assertExitCode(2);
        $this->artisan('invoices:retry-stuck-sending', ['--limit' => -1])->assertExitCode(2);
        $this->artisan('invoices:retry-stuck-sending', ['--limit' => 0])->assertExitCode(2);
    }

    public function testTheSmallestValidOptionsAreAccepted(): void
    {
        $this->artisan('invoices:retry-stuck-sending', ['--retry-after' => 1, '--limit' => 1])->assertSuccessful();
    }

    public function testRunsEveryMinuteWithoutOverlapping(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'invoices:retry-stuck-sending'))
            ->values();

        self::assertCount(1, $events);
        self::assertSame('* * * * *', $events[0]->expression, 'Every minute: retries land 15-16 minutes after the last attempt.');
        self::assertTrue($events[0]->withoutOverlapping);
        self::assertTrue($events[0]->onOneServer);
    }
}
