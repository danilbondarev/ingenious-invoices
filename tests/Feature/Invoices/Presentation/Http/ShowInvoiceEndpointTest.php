<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Presentation\Http;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/** GET /api/invoices/{id} (DESIGN.md §6). */
final class ShowInvoiceEndpointTest extends TestCase
{
    public function testInvoiceIsShownInTheDocumentedRepresentation(): void
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            StatusEnum::Sending,
            new Customer('Jane Doe', 'jane@example.com'),
            new ProductLine('Widget', 2, 1500),
            new ProductLine('Gadget', 1, 999),
        );
        $this->app->make(InvoiceRepositoryInterface::class)->add($invoice);

        $this->getJson("/api/invoices/{$invoice->id()->toString()}")
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $invoice->id()->toString(),
                'status' => 'sending',
                'customer' => ['name' => 'Jane Doe', 'email' => 'jane@example.com'],
                'product_lines' => [
                    ['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500, 'total_unit_price' => 3000],
                    ['name' => 'Gadget', 'quantity' => 1, 'unit_price' => 999, 'total_unit_price' => 999],
                ],
                'total_price' => 3999,
            ]]);
    }

    /** F10. */
    public function testUnknownInvoiceIsNotFound(): void
    {
        $this->getJson('/api/invoices/'.Uuid::uuid4()->toString())
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function testMalformedInvoiceIdIsNotFound(): void
    {
        $this->getJson('/api/invoices/not-a-uuid')->assertNotFound();
    }
}
