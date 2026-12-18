<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Http;

use Ramsey\Uuid\Uuid;

final class ViewInvoiceTest extends InvoiceFeatureTestCase
{
    public function testReturnsTheInvoiceWithComputedTotals(): void
    {
        $id = $this->createInvoice();

        $this->getJson("/api/invoices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.product_lines.0.total_unit_price', 3000)
            ->assertJsonPath('data.total_price', 3999);
    }

    public function testUppercaseIdFindsTheSameInvoice(): void
    {
        $id = $this->createInvoice();

        $this->getJson('/api/invoices/'.strtoupper($id))->assertOk()->assertJsonPath('data.id', $id);
    }

    public function testUnknownInvoiceIs404WithJsonBody(): void
    {
        $this->getJson('/api/invoices/'.Uuid::uuid4()->toString())
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function testMalformedIdIs404(): void
    {
        $this->getJson('/api/invoices/not-a-uuid')->assertNotFound();
        $this->getJson('/api/invoices/1')->assertNotFound();
    }

    public function testTheNilUuidIsNotFound(): void
    {
        $this->getJson('/api/invoices/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }

    public function testUnsupportedMethodsAreRejected(): void
    {
        $id = $this->createInvoice();

        $this->putJson("/api/invoices/{$id}", $this->payload())->assertMethodNotAllowed();
        $this->patchJson("/api/invoices/{$id}", ['status' => 'sent-to-client'])->assertMethodNotAllowed();
        $this->deleteJson("/api/invoices/{$id}")->assertMethodNotAllowed();

        self::assertSame('draft', $this->statusOf($id));
    }
}
