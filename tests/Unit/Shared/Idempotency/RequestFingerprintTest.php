<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Idempotency;

use Illuminate\Http\Request;
use Modules\Shared\Idempotency\Http\EnsureIdempotency;
use Modules\Shared\Idempotency\RequestFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestFingerprintTest extends TestCase
{
    private function request(string $method, string $uri, string $body = ''): Request
    {
        return Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    public function testTheScopeIsMethodAndPath(): void
    {
        self::assertSame('POST api/invoices', RequestFingerprint::scope($this->request('POST', '/api/invoices')));
        self::assertSame('POST api/invoices/abc/send', RequestFingerprint::scope($this->request('POST', '/api/invoices/ABC/send')));
    }

    public function testKeyOrderAndWhitespaceInJsonDoNotChangeTheFingerprint(): void
    {
        $a = $this->request('POST', '/api/invoices', '{"customer_name":"Jane","product_lines":[{"name":"W","quantity":1}]}');
        $b = $this->request('POST', '/api/invoices', "{\n  \"product_lines\": [ {\"quantity\": 1, \"name\": \"W\"} ],\n  \"customer_name\": \"Jane\"\n}");

        self::assertSame(RequestFingerprint::hash($a), RequestFingerprint::hash($b));
    }

    public function testAnEmptyBodyAnEmptyObjectAndAnEmptyListAreTheSameRequest(): void
    {
        $hashes = array_map(
            fn (string $body): string => RequestFingerprint::hash($this->request('POST', '/api/invoices/x/send', $body)),
            ['', '{}', '[]', " { } \n", '   ', "\n\t"],
        );

        self::assertCount(1, array_unique($hashes));
    }

    /**
     * @param  array{string, string, string}  $other
     */
    #[DataProvider('differentRequests')]
    public function testAnyRealDifferenceChangesTheFingerprint(array $other): void
    {
        $base = $this->request('POST', '/api/invoices', '{"customer_name":"Jane","product_lines":[{"name":"A"},{"name":"B"}],"qty":2}');

        self::assertNotSame(RequestFingerprint::hash($base), RequestFingerprint::hash($this->request(...$other)));
    }

    /** @return iterable<string, array{array{string, string, string}}> */
    public static function differentRequests(): iterable
    {
        yield 'other value' => [['POST', '/api/invoices', '{"customer_name":"John","product_lines":[{"name":"A"},{"name":"B"}],"qty":2}']];
        yield 'list order matters' => [['POST', '/api/invoices', '{"customer_name":"Jane","product_lines":[{"name":"B"},{"name":"A"}],"qty":2}']];
        yield 'integer vs float' => [['POST', '/api/invoices', '{"customer_name":"Jane","product_lines":[{"name":"A"},{"name":"B"}],"qty":2.0}']];
        yield 'integer vs string' => [['POST', '/api/invoices', '{"customer_name":"Jane","product_lines":[{"name":"A"},{"name":"B"}],"qty":"2"}']];
        yield 'other path' => [['POST', '/api/other', '{"customer_name":"Jane","product_lines":[{"name":"A"},{"name":"B"}],"qty":2}']];
    }

    public function testPathAndBodyCannotBleedIntoEachOther(): void
    {
        // Without a separator, "api/x" + "1" and "api/x1" + "" would hash identically.
        self::assertNotSame(
            RequestFingerprint::hash($this->request('POST', '/api/x', '1')),
            RequestFingerprint::hash($this->request('POST', '/api/x1', '')),
        );
    }

    public function testANonJsonBodyIsComparedByteForByte(): void
    {
        $a = $this->request('POST', '/api/x', 'name=Jane&qty=2');

        self::assertSame(RequestFingerprint::hash($a), RequestFingerprint::hash($this->request('POST', '/api/x', 'name=Jane&qty=2')));
        self::assertNotSame(RequestFingerprint::hash($a), RequestFingerprint::hash($this->request('POST', '/api/x', 'qty=2&name=Jane')));
    }

    #[DataProvider('keys')]
    public function testKeyValidation(string $key, bool $valid): void
    {
        self::assertSame($valid, EnsureIdempotency::isValidKey($key));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function keys(): iterable
    {
        yield 'uuid' => ['9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b', true];
        yield 'one character' => ['a', true];
        yield '255 characters' => [str_repeat('k', 255), true];
        yield 'empty' => ['', false];
        yield '256 characters' => [str_repeat('k', 256), false];
        yield 'contains a space' => ['my key', false];
        yield 'contains a newline' => ["key\nX-Injected: 1", false];
        yield 'non-ascii' => ['cheie-ș', false];
    }
}
