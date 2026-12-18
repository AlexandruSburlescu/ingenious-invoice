<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Idempotency;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Application\Commands\CreateInvoiceHandler;
use Modules\Shared\Idempotency\Claim;
use Modules\Shared\Idempotency\IdempotencyKeyStore;
use Modules\Shared\Idempotency\RequestFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Invoices\Http\InvoiceFeatureTestCase;

final class IdempotencyKeyTest extends InvoiceFeatureTestCase
{
    private const string KEY = '0b6c6e2a-6f1e-4a8e-9f3e-2d4c1b0a9e7f';

    /**
     * @param  array<string, mixed>  $body
     */
    private function postWithKey(string $uri, array $body = [], string $key = self::KEY): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => $key]);
    }

    // ---- create: the duplicate it exists to prevent ------------------------

    public function testARetriedCreateReplaysTheFirstResponseAndCreatesOneInvoice(): void
    {
        $first = $this->postWithKey('/api/invoices', $this->payload())->assertCreated();
        $second = $this->postWithKey('/api/invoices', $this->payload())->assertCreated();

        self::assertSame($first->json('data.id'), $second->json('data.id'));
        self::assertSame($first->getContent(), $second->getContent());
        $second->assertHeader('Location', $first->headers->get('Location'));
        $second->assertHeader('Idempotent-Replayed', 'true');
        $first->assertHeaderMissing('Idempotent-Replayed');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function testWithoutAKeyEveryCreateIsANewInvoice(): void
    {
        $this->postJson('/api/invoices', $this->payload())->assertCreated();
        $this->postJson('/api/invoices', $this->payload())->assertCreated();

        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    public function testDifferentKeysCreateDifferentInvoices(): void
    {
        $this->postWithKey('/api/invoices', $this->payload(), 'key-1')->assertCreated();
        $this->postWithKey('/api/invoices', $this->payload(), 'key-2')->assertCreated();

        $this->assertDatabaseCount('invoices', 2);
    }

    public function testTheSameBodyWithReorderedJsonStillReplays(): void
    {
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated();

        $reordered = array_reverse($this->payload(), true);
        $this->postWithKey('/api/invoices', $reordered)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertDatabaseCount('invoices', 1);
    }

    public function testReusingAKeyForADifferentRequestIsRejected(): void
    {
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated();

        $this->postWithKey('/api/invoices', $this->payload(['customer_name' => 'Someone Else']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This Idempotency-Key was already used for a different request.');

        $this->assertDatabaseCount('invoices', 1);
    }

    public function testKeysAreScopedPerEndpoint(): void
    {
        $id = $this->postWithKey('/api/invoices', $this->payload())->assertCreated()->json('data.id');

        // The same key on another endpoint is a different operation, not a mismatch.
        $this->postWithKey("/api/invoices/{$id}/send")->assertAccepted();
    }

    // ---- send ---------------------------------------------------------------

    public function testARetriedSendReplaysTheOriginal202(): void
    {
        $id = $this->createInvoice();

        $this->postWithKey("/api/invoices/{$id}/send")->assertAccepted();
        $this->postWithKey("/api/invoices/{$id}/send")->assertAccepted()->assertHeader('Idempotent-Replayed', 'true');

        self::assertCount(1, $this->notifications->sent);
    }

    public function testTheSameKeyForTwoDifferentInvoicesIsTwoOperations(): void
    {
        $a = $this->createInvoice();
        $b = $this->createInvoice();

        $this->postWithKey("/api/invoices/{$a}/send")->assertAccepted();
        $this->postWithKey("/api/invoices/{$b}/send")->assertAccepted()->assertHeaderMissing('Idempotent-Replayed');

        self::assertCount(2, $this->notifications->sent);
    }

    // ---- what gets stored --------------------------------------------------

    public function testClientErrorsAreStoredAndReplayed(): void
    {
        $invalid = $this->payload(['customer_email' => 'not-an-email']);

        $this->postWithKey('/api/invoices', $invalid)->assertUnprocessable();
        $this->postWithKey('/api/invoices', $invalid)
            ->assertUnprocessable()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonValidationErrors(['customer_email']);
    }

    public function testServerErrorsAreNotStoredSoTheClientCanRetry(): void
    {
        $this->app->bind(CreateInvoiceHandler::class, static fn () => throw new RuntimeException('Database down'));
        $this->postWithKey('/api/invoices', $this->payload())->assertServerError();
        $this->assertDatabaseCount('idempotency_keys', 0);

        $this->app->offsetUnset(CreateInvoiceHandler::class);
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function testAReplayIsJsonEvenWithoutAnAcceptHeader(): void
    {
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated();

        $this->call('POST', '/api/invoices', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => self::KEY,
        ], json_encode($this->payload(), JSON_THROW_ON_ERROR))
            ->assertCreated()
            ->assertHeader('Content-Type', 'application/json');
    }

    // ---- concurrency & crashes ----------------------------------------------

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function startedElsewhere(int $secondsAgo, ?array $body = null, int $expiresInHours = 24): void
    {
        $request = Request::create('/api/invoices', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body ?? $this->payload(), JSON_THROW_ON_ERROR));
        $now = CarbonImmutable::now('UTC');

        DB::table('idempotency_keys')->insert([
            'scope' => RequestFingerprint::scope($request),
            'key_hash' => IdempotencyKeyStore::hashKey(self::KEY),
            'request_hash' => RequestFingerprint::hash($request),
            'status' => 'in_progress',
            'locked_at' => $now->subSeconds($secondsAgo),
            'expires_at' => $now->addHours($expiresInHours),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function testARetryWhileTheFirstRequestIsStillRunningGetsA409(): void
    {
        $this->startedElsewhere(secondsAgo: 5);

        $this->postWithKey('/api/invoices', $this->payload())
            ->assertConflict()
            ->assertHeader('Retry-After', '1');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testAKeyLeftInProgressByACrashedRequestIsTakenOverAfterSixtySeconds(): void
    {
        $this->startedElsewhere(secondsAgo: IdempotencyKeyStore::STALE_AFTER_SECONDS);

        $this->postWithKey('/api/invoices', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertDatabaseHas('idempotency_keys', ['key_hash' => IdempotencyKeyStore::hashKey(self::KEY), 'status' => 'completed']);
    }

    public function testATakenOverKeyIsLockedAgainSoASecondRetryWaits(): void
    {
        $this->startedElsewhere(secondsAgo: 120);
        $store = $this->app->make(IdempotencyKeyStore::class);
        $request = Request::create('/api/invoices', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($this->payload(), JSON_THROW_ON_ERROR));
        $scope = RequestFingerprint::scope($request);
        $hash = RequestFingerprint::hash($request);

        [$first] = $store->claim($scope, self::KEY, $hash);
        [$second] = $store->claim($scope, self::KEY, $hash);

        self::assertSame(Claim::Acquired, $first, 'The crashed request is taken over.');
        self::assertSame(Claim::InProgress, $second, 'The takeover holds the key: no second run.');
    }

    public function testACrashedKeyCannotBeTakenOverByADifferentRequest(): void
    {
        $this->startedElsewhere(secondsAgo: 120, body: $this->payload(['customer_name' => 'Original']));

        $this->postWithKey('/api/invoices', $this->payload())->assertUnprocessable();

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testAKeyThatExpiredWhileInProgressIsTreatedAsNew(): void
    {
        $this->startedElsewhere(secondsAgo: 5, expiresInHours: 0);

        $this->postWithKey('/api/invoices', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    }

    // ---- expiry --------------------------------------------------------------

    public function testAKeyIsForgottenAfterTwentyFourHours(): void
    {
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated();

        $this->travel(23)->hours();
        $this->postWithKey('/api/invoices', $this->payload())->assertHeader('Idempotent-Replayed', 'true');

        $this->travel(1)->hours();
        $this->postWithKey('/api/invoices', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertDatabaseCount('invoices', 2);
    }

    public function testExpiredKeysArePrunedDaily(): void
    {
        $this->postWithKey('/api/invoices', $this->payload(), 'old')->assertCreated();
        $this->travel(25)->hours();
        $this->postWithKey('/api/invoices', $this->payload(), 'fresh')->assertCreated();

        $this->artisan('idempotency:prune')->expectsOutputToContain('Pruned 1')->assertSuccessful();

        self::assertSame([IdempotencyKeyStore::hashKey('fresh')], DB::table('idempotency_keys')->pluck('key_hash')->all());

        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn ($e): bool => str_contains((string) $e->command, 'idempotency:prune'))
            ->values();
        self::assertCount(1, $events);
        self::assertSame('0 0 * * *', $events[0]->expression);
    }

    // ---- the key itself -------------------------------------------------------

    public function testKeysAreCaseSensitive(): void
    {
        $this->postWithKey('/api/invoices', $this->payload(), 'retry-abc')->assertCreated();
        $this->postWithKey('/api/invoices', $this->payload(), 'RETRY-ABC')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertDatabaseCount('invoices', 2);
    }

    public function testOnlyAHashOfTheKeyIsStored(): void
    {
        // Hashing is what makes keys case-sensitive on MySQL too, whose default collation ignores case.
        $this->postWithKey('/api/invoices', $this->payload(), 'Secret-Looking-Key')->assertCreated();

        self::assertSame(
            [hash('sha256', 'Secret-Looking-Key')],
            DB::table('idempotency_keys')->pluck('key_hash')->all(),
        );
    }

    public function testTheHeaderNameIsCaseInsensitive(): void
    {
        $this->postJson('/api/invoices', $this->payload(), ['idempotency-key' => self::KEY])->assertCreated();
        $this->postJson('/api/invoices', $this->payload(), ['IDEMPOTENCY-KEY' => self::KEY])
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertDatabaseCount('invoices', 1);
    }

    public function testASendRetriedWithAnEmptyJsonObjectStillReplays(): void
    {
        $id = $this->createInvoice();

        $this->call('POST', "/api/invoices/{$id}/send", [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => self::KEY], '')
            ->assertAccepted();
        $this->postWithKey("/api/invoices/{$id}/send", [])->assertAccepted()->assertHeader('Idempotent-Replayed', 'true');
    }

    public function testReadsIgnoreTheHeader(): void
    {
        $id = $this->createInvoice();

        $this->getJson("/api/invoices/{$id}", ['Idempotency-Key' => self::KEY])->assertOk();
        $this->getJson("/api/invoices/{$id}", ['Idempotency-Key' => ''])->assertOk();

        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    // ---- malformed keys -------------------------------------------------------

    #[DataProvider('badKeys')]
    public function testAMalformedKeyIsA400AndNothingRuns(string $key): void
    {
        $this->postWithKey('/api/invoices', $this->payload(), $key)
            ->assertBadRequest()
            ->assertExactJson(['message' => 'The Idempotency-Key header must be 1-255 printable ASCII characters.']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('k', 256)];
        yield 'spaces' => ['my retry key'];
    }
}
