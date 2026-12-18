<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Real clients don't always send "Accept: application/json". Laravel's default
 * for such clients is a 302 redirect to "/" on validation errors and an HTML
 * page on 404/405. An API must answer with JSON and the right status, always.
 */
final class NoRedirectsTest extends InvoiceFeatureTestCase
{
    /**
     * A plain request: no Accept header, no JSON helpers.
     *
     * @param  array<string, mixed>  $body
     */
    private function plain(string $method, string $uri, array $body = []): TestResponse
    {
        return $method === 'GET'
            ? $this->get($uri)
            : $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('failingRequests')]
    public function testFailuresAreJsonWithTheRightStatusNeverRedirectsOrHtml(string $method, string $uri, array $body, int $status): void
    {
        $response = $this->plain($method, $uri, $body);

        self::assertFalse($response->isRedirection(), "{$method} {$uri} redirected to ".$response->headers->get('Location'));
        $response->assertStatus($status);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJsonStructure(['message']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int}> */
    public static function failingRequests(): iterable
    {
        $unknown = '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b';

        yield 'create with invalid input' => ['POST', '/api/invoices', ['customer_name' => ''], 422];
        yield 'view unknown invoice' => ['GET', "/api/invoices/{$unknown}", [], 404];
        yield 'view malformed id' => ['GET', '/api/invoices/not-a-uuid', [], 404];
        yield 'send unknown invoice' => ['POST', "/api/invoices/{$unknown}/send", [], 404];
        yield 'wrong method' => ['DELETE', "/api/invoices/{$unknown}", [], 405];
        yield 'unknown api route' => ['GET', '/api/nothing-here', [], 404];
        yield 'unknown webhook action' => ['GET', "/api/notification/hook/bounced/{$unknown}", [], 404];
    }

    public function testValidationErrorsListTheFieldsWithoutAnAcceptHeader(): void
    {
        $this->plain('POST', '/api/invoices', ['customer_name' => 'Jane'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_email']);
    }

    public function testDomainRejectionsAreJsonWithoutAnAcceptHeader(): void
    {
        $empty = $this->createInvoice(['product_lines' => []]);
        $sent = $this->createInvoice();
        $this->sendInvoice($sent)->assertAccepted();

        $this->plain('POST', "/api/invoices/{$empty}/send")->assertUnprocessable()->assertHeader('Content-Type', 'application/json');
        $this->plain('POST', "/api/invoices/{$sent}/send")->assertConflict()->assertHeader('Content-Type', 'application/json');
    }

    public function testSuccessesWorkWithoutAnAcceptHeader(): void
    {
        $id = $this->plain('POST', '/api/invoices', $this->payload())->assertCreated()->json('data.id');

        $this->plain('GET', "/api/invoices/{$id}")->assertOk()->assertJsonPath('data.id', $id);
        $this->plain('POST', "/api/invoices/{$id}/send")->assertAccepted();
    }

    public function testATrailingSlashIsRoutedNotRedirected(): void
    {
        $id = $this->postJson('/api/invoices/', $this->payload())->assertCreated()->json('data.id');

        $this->getJson("/api/invoices/{$id}/")->assertOk();
    }
}
