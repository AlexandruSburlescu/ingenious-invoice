<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use InvalidArgumentException;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredCommand;
use Modules\Invoices\Application\Commands\MarkInvoiceDeliveredHandler;
use Modules\Invoices\Application\Commands\RetryReport;
use Modules\Invoices\Application\Commands\RetryStuckSendingInvoicesCommand;
use Modules\Invoices\Application\Commands\RetryStuckSendingInvoicesHandler;
use Modules\Invoices\Application\Commands\SendInvoiceCommand;
use Modules\Invoices\Application\Commands\SendInvoiceHandler;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Invoices\InvoiceMother;

final class RetryStuckSendingInvoicesHandlerTest extends HandlerTestCase
{
    private function retry(int $limit = 100): RetryReport
    {
        return (new RetryStuckSendingInvoicesHandler($this->invoices, $this->notifier, $this->transactions, $this->clock, $this->logger))
            ->handle(new RetryStuckSendingInvoicesCommand(retryAfterSeconds: 900, limit: $limit));
    }

    /** Stores an invoice whose last attempt was $minutes ago. */
    private function sendingSince(int $minutes): Invoice
    {
        $invoice = InvoiceMother::sending($this->clock->now()->modify("-{$minutes} minutes"));
        $this->invoices->save($invoice);

        return $invoice;
    }

    private function reloaded(Invoice $invoice): Invoice
    {
        return $this->invoices->find($invoice->id());
    }

    private function deliver(Invoice $invoice): void
    {
        (new MarkInvoiceDeliveredHandler($this->invoices, $this->transactions, $this->logger))
            ->handle(new MarkInvoiceDeliveredCommand($invoice->id()->value));
    }

    // ---- what gets retried -------------------------------------------------

    public function testResendsAnInvoiceUnconfirmedForFifteenMinutes(): void
    {
        $stuck = $this->sendingSince(16);

        $report = $this->retry();

        self::assertSame(1, $report->retried);
        self::assertSame([$stuck->id()->value], $this->notifier->sent);
        self::assertSame(2, $this->reloaded($stuck)->sendAttempts());
        self::assertEquals($this->clock->now(), $this->reloaded($stuck)->lastSendAttemptAt());
        self::assertSame(StatusEnum::Sending, $this->reloaded($stuck)->status());
    }

    public function testLeavesRecentAttemptsAlone(): void
    {
        $this->sendingSince(14);

        self::assertEquals(new RetryReport, $this->retry());
        self::assertSame([], $this->notifier->sent);
    }

    public function testExactlyFifteenMinutesIsNotYetDueButOneSecondLaterIs(): void
    {
        $invoice = InvoiceMother::sending($this->clock->now()->modify('-15 minutes'));
        $this->invoices->save($invoice);

        self::assertSame(0, $this->retry()->retried, 'At exactly 15:00 the attempt still has time to be confirmed.');

        $this->clock->advance('+1 second');
        self::assertSame(1, $this->retry()->retried);
    }

    public function testEachRetryIsClaimedUnderTheRowLock(): void
    {
        $stuck = $this->sendingSince(16);

        $this->retry();

        self::assertSame([$stuck->id()->value], $this->invoices->lockedIds);
    }

    public function testIgnoresDraftsAndDeliveredInvoices(): void
    {
        $this->invoices->save(InvoiceMother::draft());
        $this->invoices->save(InvoiceMother::sentToClient());
        $this->clock->advance('+1 day');

        self::assertEquals(new RetryReport, $this->retry());
        self::assertSame([], $this->notifier->sent);
    }

    // ---- the failure cases it exists for ------------------------------------

    public function testRecoversFromAProviderFailureDuringTheOriginalSend(): void
    {
        $invoice = InvoiceMother::draft();
        $this->invoices->save($invoice);
        $this->notifier->failWith(new RuntimeException('SMTP down'));
        (new SendInvoiceHandler($this->invoices, $this->notifier, $this->transactions, $this->clock, $this->logger))
            ->handle(new SendInvoiceCommand($invoice->id()->value));

        $this->notifier->succeed();
        $this->clock->advance('+15 minutes +1 second');
        $this->retry();

        self::assertCount(2, $this->notifier->sent);
        self::assertSame(2, $this->reloaded($invoice)->sendAttempts());
    }

    public function testRecoversFromACrashBetweenCommittingAndCallingTheProvider(): void
    {
        // "sending" was committed, then the process died: the provider was never called.
        $stuck = $this->sendingSince(20);

        $this->retry();

        self::assertSame([$stuck->id()->value], $this->notifier->sent);
    }

    public function testRecoversFromALostDeliveryConfirmation(): void
    {
        // The provider took the email, but its webhook never arrived.
        $stuck = $this->sendingSince(16);

        $this->retry();
        $this->deliver($stuck);

        self::assertSame(StatusEnum::SentToClient, $this->reloaded($stuck)->status());
        self::assertSame(2, $this->reloaded($stuck)->sendAttempts());
    }

    // ---- never twice for one attempt ----------------------------------------

    public function testAnImmediateSecondRunDoesNotSendAgain(): void
    {
        $this->sendingSince(16);

        $this->retry();
        $second = $this->retry();

        self::assertCount(1, $this->notifier->sent);
        self::assertSame(0, $second->retried);
    }

    public function testAnOverlappingRunThatListedTheSameInvoiceSkipsIt(): void
    {
        // Run B listed the invoice, then run A claimed and sent it before B took the lock.
        $stuck = $this->sendingSince(16);
        $this->invoices->afterListingStuck = function (): void {
            $this->invoices->afterListingStuck = null;
            $this->retry(); // run A, completing in between
        };

        $runB = $this->retry();

        self::assertSame(1, $runB->skipped);
        self::assertCount(1, $this->notifier->sent, 'Only run A emailed.');
        self::assertSame(2, $this->reloaded($stuck)->sendAttempts());
    }

    public function testASkippedInvoiceDoesNotStopTheRestOfTheRun(): void
    {
        $delivered = $this->sendingSince(40);
        $next = $this->sendingSince(30);
        $this->invoices->afterListingStuck = fn () => $this->deliver($delivered);

        $report = $this->retry();

        self::assertSame(1, $report->skipped);
        self::assertSame(1, $report->retried);
        self::assertSame([$next->id()->value], $this->notifier->sent);
    }

    public function testAnAbandonedInvoiceDoesNotStopTheRestOfTheRun(): void
    {
        $exhausted = InvoiceMother::sending($this->clock->now()->modify('-2 hours'));
        while ($exhausted->hasSendAttemptsLeft()) {
            $exhausted->recordSendAttempt($this->clock->now()->modify('-1 hour'));
        }
        $this->invoices->save($exhausted);
        $next = $this->sendingSince(30);

        $report = $this->retry();

        self::assertSame(1, $report->abandoned);
        self::assertSame(1, $report->retried);
        self::assertSame([$next->id()->value], $this->notifier->sent);
    }

    public function testAnInvoiceDeletedBetweenListingAndClaimingIsSkippedNotACrash(): void
    {
        $stuck = $this->sendingSince(16);
        $this->invoices->afterListingStuck = fn () => $this->invoices->forget($stuck->id());

        $report = $this->retry();

        self::assertSame(1, $report->skipped);
        self::assertSame(0, $report->failed);
    }

    public function testASuccessfulRetryIsLoggedWithTheInvoiceAndAttempt(): void
    {
        $stuck = $this->sendingSince(16);

        $this->retry();

        self::assertSame(['info'], $this->logger->levels());
        self::assertSame(['invoice_id' => $stuck->id()->value, 'attempt' => 2], $this->logger->records[0]['context']);
    }

    public function testAnInvoiceDeliveredBetweenListingAndClaimingIsSkipped(): void
    {
        $stuck = $this->sendingSince(16);
        $this->invoices->afterListingStuck = fn () => $this->deliver($stuck);

        $report = $this->retry();

        self::assertSame(1, $report->skipped);
        self::assertSame([], $this->notifier->sent);
        self::assertSame(StatusEnum::SentToClient, $this->reloaded($stuck)->status());
    }

    public function testNoTransactionIsOpenWhileTheNotifierRuns(): void
    {
        $this->sendingSince(16);

        $this->retry();

        self::assertSame([false], $this->notifier->calledInsideTransaction);
    }

    // ---- giving up ---------------------------------------------------------

    public function testRetriesEveryFifteenMinutesThenGivesTheInvoiceBackToAHuman(): void
    {
        $invoice = $this->sendingSince(16);
        $this->notifier->failWith(new RuntimeException('still down'));

        for ($run = 0; $run < 4; $run++) {
            $this->retry();
            $this->clock->advance('+15 minutes +1 second');
        }
        self::assertSame(Invoice::MAX_SEND_ATTEMPTS, $this->reloaded($invoice)->sendAttempts());
        self::assertSame(StatusEnum::Sending, $this->reloaded($invoice)->status());

        $report = $this->retry();

        self::assertSame(1, $report->abandoned);
        self::assertSame(4, count($this->notifier->sent), '4 retries after the original attempt.');
        self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());
        self::assertSame(0, $this->reloaded($invoice)->sendAttempts());
        $critical = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'critical'));
        self::assertCount(1, $critical);
        self::assertSame(['invoice_id' => $invoice->id()->value, 'attempts' => Invoice::MAX_SEND_ATTEMPTS], $critical[0]['context']);
    }

    public function testTheLastAttemptGetsItsFullFifteenMinutesBeforeGivingUp(): void
    {
        // Attempt 5 of 5 went out 5 minutes ago: it must be left alone, not abandoned yet.
        $invoice = InvoiceMother::sending($this->clock->now()->modify('-1 hour'));
        while ($invoice->hasSendAttemptsLeft()) {
            $invoice->recordSendAttempt($this->clock->now()->modify('-5 minutes'));
        }
        $this->invoices->save($invoice);

        $report = $this->retry();

        self::assertEquals(new RetryReport, $report);
        self::assertSame(StatusEnum::Sending, $this->reloaded($invoice)->status());

        $this->clock->advance('+10 minutes +1 second');
        self::assertSame(1, $this->retry()->abandoned);
    }

    public function testALateConfirmationAfterGivingUpIsIgnoredWithAWarning(): void
    {
        $invoice = $this->sendingSince(16);
        $this->notifier->failWith(new RuntimeException('down'));
        for ($run = 0; $run < 5; $run++) {
            $this->retry();
            $this->clock->advance('+15 minutes +1 second');
        }
        $this->logger->records = [];

        $this->deliver($invoice); // the provider finally delivered one of the attempts

        self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());
        self::assertSame(['warning'], $this->logger->levels());
    }

    public function testAConfirmationArrivingDuringTheRetryCompletesIt(): void
    {
        $stuck = $this->sendingSince(16);
        $this->notifier->beforeOutcome(fn (Invoice $i) => $this->deliver($i));

        $report = $this->retry();

        self::assertSame(1, $report->retried);
        self::assertSame(StatusEnum::SentToClient, $this->reloaded($stuck)->status());
    }

    public function testAnAbandonedInvoiceCanBeSentAgainByAHuman(): void
    {
        $invoice = $this->sendingSince(16);
        $this->notifier->failWith(new RuntimeException('down'));
        for ($run = 0; $run < 5; $run++) {
            $this->retry();
            $this->clock->advance('+15 minutes +1 second');
        }
        self::assertSame(StatusEnum::Draft, $this->reloaded($invoice)->status());

        $this->notifier->succeed();
        $result = (new SendInvoiceHandler($this->invoices, $this->notifier, $this->transactions, $this->clock, $this->logger))
            ->handle(new SendInvoiceCommand($invoice->id()->value));

        self::assertTrue($result->newlySent);
        self::assertSame(1, $this->reloaded($invoice)->sendAttempts());
    }

    // ---- resilience --------------------------------------------------------

    public function testAFailedRetryIsCountedLoggedAndLeftForTheNextRun(): void
    {
        $stuck = $this->sendingSince(16);
        $this->notifier->failWith(new RuntimeException('still down'));

        $report = $this->retry();

        self::assertSame(1, $report->failed);
        self::assertSame(StatusEnum::Sending, $this->reloaded($stuck)->status());
        self::assertSame(2, $this->reloaded($stuck)->sendAttempts(), 'The attempt counts even though it failed.');
        self::assertSame(['error'], $this->logger->levels());
        self::assertSame($stuck->id()->value, $this->logger->records[0]['context']['invoice_id']);
        self::assertSame(2, $this->logger->records[0]['context']['attempt']);
    }

    public function testOneFailingInvoiceDoesNotStopTheOthers(): void
    {
        $this->sendingSince(40);
        $second = $this->sendingSince(30);
        $this->transactions->failOnTransaction = 1;

        $report = $this->retry();

        self::assertSame(1, $report->failed);
        self::assertSame(1, $report->retried);
        self::assertSame([$second->id()->value], $this->notifier->sent);
        $errors = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertArrayHasKey('invoice_id', $errors[0]['context']);
        self::assertInstanceOf(RuntimeException::class, $errors[0]['context']['exception']);
    }

    public function testOldestFirstAndRespectsTheLimit(): void
    {
        $this->sendingSince(20);
        $oldest = $this->sendingSince(60);
        $this->sendingSince(40);

        $report = $this->retry(limit: 1);

        self::assertSame(1, $report->retried);
        self::assertSame([$oldest->id()->value], $this->notifier->sent);
    }

    public function testTheSmallestValidArgumentsAreAccepted(): void
    {
        $command = new RetryStuckSendingInvoicesCommand(1, 1);

        self::assertSame(1, $command->retryAfterSeconds);
        self::assertSame(1, $command->limit);
    }

    public function testDefaultsAreFifteenMinutesAndOneHundredInvoices(): void
    {
        $command = new RetryStuckSendingInvoicesCommand;

        self::assertSame(900, $command->retryAfterSeconds);
        self::assertSame(100, $command->limit);
    }

    #[DataProvider('invalidArguments')]
    public function testRejectsNonsenseArguments(int $retryAfter, int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RetryStuckSendingInvoicesCommand($retryAfter, $limit);
    }

    /** @return iterable<string, array{int, int}> */
    public static function invalidArguments(): iterable
    {
        yield 'zero wait' => [0, 10];
        yield 'negative wait' => [-60, 10];
        yield 'zero limit' => [900, 0];
    }
}
