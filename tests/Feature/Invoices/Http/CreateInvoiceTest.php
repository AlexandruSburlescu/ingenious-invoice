<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class CreateInvoiceTest extends InvoiceFeatureTestCase
{
    public function testCreatesADraftAndReturnsTheFullInvoice(): void
    {
        $response = $this->postJson('/api/invoices', $this->payload());

        $response->assertCreated()
            ->assertExactJson([
                'data' => [
                    'id' => $response->json('data.id'),
                    'status' => 'draft',
                    'customer_name' => 'Jane Doe',
                    'customer_email' => 'jane@example.com',
                    'product_lines' => [
                        ['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500, 'total_unit_price' => 3000],
                        ['name' => 'Gadget', 'quantity' => 1, 'unit_price' => 999, 'total_unit_price' => 999],
                    ],
                    'total_price' => 3999,
                ],
            ]);

        $id = $response->json('data.id');
        self::assertTrue(Uuid::isValid($id));
        $response->assertHeader('Location', route('invoices.show', ['invoice' => $id]));

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('invoice_product_lines', 2);
        self::assertSame([], $this->notifications->sent);
    }

    public function testPersistedInvoiceReadsBackIdentically(): void
    {
        $created = $this->postJson('/api/invoices', $this->payload())->json();

        $this->getJson("/api/invoices/{$created['data']['id']}")->assertOk()->assertExactJson($created);
    }

    public function testProductLinesCanBeOmitted(): void
    {
        $this->postJson('/api/invoices', ['customer_name' => 'Jane', 'customer_email' => 'jane@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.product_lines', [])
            ->assertJsonPath('data.total_price', 0)
            ->assertJsonPath('data.status', 'draft');
    }

    public function testProductLinesCanBeEmpty(): void
    {
        $this->postJson('/api/invoices', $this->payload(['product_lines' => []]))
            ->assertCreated()
            ->assertJsonPath('data.product_lines', [])
            ->assertJsonPath('data.total_price', 0);
    }

    public function testClientCannotChooseTheIdOrStatus(): void
    {
        $chosenId = Uuid::uuid4()->toString();

        $response = $this->postJson('/api/invoices', $this->payload([
            'id' => $chosenId,
            'status' => 'sent-to-client',
            'total_price' => 1,
        ]))->assertCreated();

        self::assertNotSame($chosenId, $response->json('data.id'));
        $response->assertJsonPath('data.status', 'draft')->assertJsonPath('data.total_price', 3999);
        $this->assertDatabaseMissing('invoices', ['id' => $chosenId]);
    }

    public function testClientSuppliedLineTotalsAreIgnored(): void
    {
        $this->postJson('/api/invoices', $this->payload([
            'product_lines' => [['name' => 'Widget', 'quantity' => 2, 'unit_price' => 10, 'total_unit_price' => 1, 'id' => 'x']],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.product_lines.0.total_unit_price', 20)
            ->assertJsonPath('data.total_price', 20);
    }

    public function testLinesKeepTheOrderTheyWereSubmittedIn(): void
    {
        $names = ['zeta', 'alpha', 'mu', 'beta', 'omega', 'delta', 'kappa', 'gamma'];

        $id = $this->createInvoice([
            'product_lines' => array_map(static fn (string $n): array => ['name' => $n, 'quantity' => 1, 'unit_price' => 1], $names),
        ]);

        self::assertSame($names, array_column($this->getJson("/api/invoices/{$id}")->json('data.product_lines'), 'name'));
    }

    public function testTextIsTrimmed(): void
    {
        $this->postJson('/api/invoices', $this->payload([
            'customer_name' => '  Jane  ',
            'product_lines' => [['name' => ' Widget ', 'quantity' => 1, 'unit_price' => 1]],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Jane')
            ->assertJsonPath('data.product_lines.0.name', 'Widget');
    }

    public function testLargestAllowedValuesAreAcceptedWithoutLosingPrecision(): void
    {
        $max = 2_147_483_647;

        $this->postJson('/api/invoices', $this->payload([
            'product_lines' => [['name' => 'Big', 'quantity' => $max, 'unit_price' => $max]],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.product_lines.0.total_unit_price', $max * $max)
            ->assertJsonPath('data.total_price', $max * $max);
    }

    public function testATotalBeyondTheIntegerRangeIsRejected(): void
    {
        $max = 2_147_483_647;
        $line = ['name' => 'Big', 'quantity' => $max, 'unit_price' => $max];

        $this->postJson('/api/invoices', $this->payload(['product_lines' => [$line, $line, $line]]))
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidInputIsRejectedWithFieldErrors(array $overrides, string $field): void
    {
        $this->postJson('/api/invoices', $this->payload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_product_lines', 0);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): iterable
    {
        $line = static fn (array $l): array => ['product_lines' => [array_replace(['name' => 'Widget', 'quantity' => 1, 'unit_price' => 100], $l)]];

        yield 'missing name' => [['customer_name' => null], 'customer_name'];
        yield 'blank name' => [['customer_name' => '   '], 'customer_name'];
        yield 'name not a string' => [['customer_name' => ['x']], 'customer_name'];
        yield 'name too long' => [['customer_name' => str_repeat('a', 256)], 'customer_name'];
        yield 'missing email' => [['customer_email' => null], 'customer_email'];
        yield 'email not a string' => [['customer_email' => ['jane@example.com']], 'customer_email'];
        yield 'invalid email' => [['customer_email' => 'not-an-email'], 'customer_email'];
        yield 'email too long' => [['customer_email' => str_repeat('a', 250).'@example.com'], 'customer_email'];
        yield 'lines not an array' => [['product_lines' => 'widget'], 'product_lines'];
        yield 'lines as object' => [['product_lines' => ['a' => ['name' => 'W', 'quantity' => 1, 'unit_price' => 1]]], 'product_lines'];
        yield 'too many lines' => [['product_lines' => array_fill(0, 101, ['name' => 'W', 'quantity' => 1, 'unit_price' => 1])], 'product_lines'];
        yield 'line not an object' => [['product_lines' => ['widget']], 'product_lines.0'];
        yield 'line name missing' => [$line(['name' => null]), 'product_lines.0.name'];
        yield 'line name blank' => [$line(['name' => '  ']), 'product_lines.0.name'];
        yield 'line name too long' => [$line(['name' => str_repeat('a', 256)]), 'product_lines.0.name'];
        yield 'quantity missing' => [$line(['quantity' => null]), 'product_lines.0.quantity'];
        yield 'quantity zero' => [$line(['quantity' => 0]), 'product_lines.0.quantity'];
        yield 'quantity negative' => [$line(['quantity' => -3]), 'product_lines.0.quantity'];
        yield 'quantity float' => [$line(['quantity' => 1.5]), 'product_lines.0.quantity'];
        yield 'quantity numeric string' => [$line(['quantity' => '2']), 'product_lines.0.quantity'];
        yield 'quantity boolean' => [$line(['quantity' => true]), 'product_lines.0.quantity'];
        yield 'quantity above column max' => [$line(['quantity' => 2_147_483_648]), 'product_lines.0.quantity'];
        yield 'unit price missing' => [$line(['unit_price' => null]), 'product_lines.0.unit_price'];
        yield 'unit price zero' => [$line(['unit_price' => 0]), 'product_lines.0.unit_price'];
        yield 'unit price negative' => [$line(['unit_price' => -100]), 'product_lines.0.unit_price'];
        yield 'unit price float' => [$line(['unit_price' => 19.99]), 'product_lines.0.unit_price'];
        yield 'unit price numeric string' => [$line(['unit_price' => '100']), 'product_lines.0.unit_price'];
        yield 'unit price above column max' => [$line(['unit_price' => 2_147_483_648]), 'product_lines.0.unit_price'];
    }

    /**
     * postJson() would encode 2.0 as 2, so send the raw body a client would send.
     */
    public function testWholeNumberFloatsInTheRawJsonAreRejected(): void
    {
        $body = '{"customer_name":"Jane","customer_email":"jane@example.com",'
            .'"product_lines":[{"name":"Widget","quantity":2.0,"unit_price":100.0}]}';

        $this->call('POST', '/api/invoices', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_lines.0.quantity', 'product_lines.0.unit_price']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testInternationalEmailsAreAcceptedAndKeptAsTyped(): void
    {
        $this->postJson('/api/invoices', $this->payload(['customer_name' => 'Ștefan', 'customer_email' => 'ștefan@țară.ro']))
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Ștefan')
            ->assertJsonPath('data.customer_email', 'ștefan@țară.ro');
    }

    /**
     * The edge uses the domain's own email rule, so anything that passes
     * validation is accepted by the domain: never a 422 without field errors.
     */
    #[DataProvider('borderlineEmails')]
    public function testHttpValidationAndTheDomainAgreeOnEmails(string $email, bool $valid): void
    {
        $response = $this->postJson('/api/invoices', $this->payload(['customer_email' => $email]));

        $valid
            ? $response->assertCreated()
            : $response->assertUnprocessable()->assertJsonValidationErrors(['customer_email']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function borderlineEmails(): iterable
    {
        yield 'plus addressing' => ['jane+invoices@example.com', true];
        yield 'uppercase' => ['Jane@Example.COM', true];
        yield 'no top-level domain' => ['jane@localhost', false];
        yield 'two ats' => ['jane@doe@example.com', false];
        yield 'trailing dot' => ['jane@example.', false];
        yield 'spaces inside' => ['ja ne@example.com', false];
    }

    public function testMalformedJsonIsAValidationErrorNotACrash(): void
    {
        $this->call('POST', '/api/invoices', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"customer_name": "Jane", ')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_name', 'customer_email']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function testExactlyOneHundredLinesAreAccepted(): void
    {
        $this->postJson('/api/invoices', $this->payload([
            'product_lines' => array_fill(0, 100, ['name' => 'W', 'quantity' => 1, 'unit_price' => 1]),
        ]))->assertCreated()->assertJsonCount(100, 'data.product_lines')->assertJsonPath('data.total_price', 100);
    }

    public function testNullProductLinesAreRejectedNotTreatedAsEmpty(): void
    {
        $this->postJson('/api/invoices', $this->payload(['product_lines' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_lines']);
    }

    /**
     * HTML forms send every value as text, so "2" is not an integer: this API is JSON-only.
     */
    public function testAFormEncodedPostIsACleanValidationErrorNotACrash(): void
    {
        $this->post('/api/invoices', [
            'customer_name' => 'Jane',
            'customer_email' => 'jane@example.com',
            'product_lines' => [['name' => 'Widget', 'quantity' => '2', 'unit_price' => '100']],
        ])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['product_lines.0.quantity', 'product_lines.0.unit_price']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /**
     * A key that is absent is different from a key set to null: only "required" catches it.
     */
    #[DataProvider('lineFields')]
    public function testALineWithAFieldMissingEntirelyIsAFieldError(string $field): void
    {
        $line = ['name' => 'Widget', 'quantity' => 1, 'unit_price' => 100];
        unset($line[$field]);

        $this->postJson('/api/invoices', $this->payload(['product_lines' => [$line]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["product_lines.0.{$field}"]);
    }

    /** @return iterable<string, array{string}> */
    public static function lineFields(): iterable
    {
        yield 'name' => ['name'];
        yield 'quantity' => ['quantity'];
        yield 'unit_price' => ['unit_price'];
    }

    public function testAnEmptyLineIsAFieldErrorForEachField(): void
    {
        $this->postJson('/api/invoices', $this->payload(['product_lines' => [[]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_lines.0.name', 'product_lines.0.quantity', 'product_lines.0.unit_price']);
    }

    public function testOneBadLineRejectsTheWholeInvoice(): void
    {
        $this->postJson('/api/invoices', $this->payload([
            'product_lines' => [
                ['name' => 'Good', 'quantity' => 1, 'unit_price' => 1],
                ['name' => 'Bad', 'quantity' => 0, 'unit_price' => 1],
            ],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['product_lines.1.quantity']);

        $this->assertDatabaseCount('invoices', 0);
    }
}
