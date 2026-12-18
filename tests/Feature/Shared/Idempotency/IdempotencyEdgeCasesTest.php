<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Idempotency;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Shared\Idempotency\Http\EnsureIdempotency;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Invoices\Http\InvoiceFeatureTestCase;

final class IdempotencyEdgeCasesTest extends InvoiceFeatureTestCase
{
    public function testAnExceptionEscapingTheRequestReleasesTheKey(): void
    {
        // Laravel normally turns exceptions into 500 responses before they reach the
        // middleware; if one does escape, the key must not stay "in progress".
        $middleware = $this->app->make(EnsureIdempotency::class);
        $request = Request::create('/api/invoices', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'escaping-exception',
        ], content: '{}');

        try {
            $middleware->handle($request, static fn (): Response => throw new LogicException('boom'));
            self::fail('Expected the exception to propagate.');
        } catch (LogicException) {
            $this->assertDatabaseCount('idempotency_keys', 0);
        }

        $retry = $middleware->handle($request, static fn (): Response => new Response('ok', 201));
        self::assertSame(201, $retry->getStatusCode());
    }

    public function testAReplayStillWorksIfTheStoredHeadersAreCorrupted(): void
    {
        $key = ['Idempotency-Key' => 'corrupted-headers'];
        $first = $this->postJson('/api/invoices', $this->payload(), $key)->assertCreated();
        DB::table('idempotency_keys')->update(['response_headers' => '{not json']);

        $this->postJson('/api/invoices', $this->payload(), $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('invoices', 1);
    }
}
