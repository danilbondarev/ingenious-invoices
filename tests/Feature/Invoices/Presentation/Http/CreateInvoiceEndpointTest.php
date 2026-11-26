<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Presentation\Http;

use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/** POST /api/invoices (DESIGN.md §6). */
final class CreateInvoiceEndpointTest extends TestCase
{
    public function testDraftInvoiceIsCreatedWithComputedTotals(): void
    {
        $response = $this->postJson('/api/invoices', self::payload());

        $response->assertCreated()->assertJson(['data' => [
            'status' => 'draft',
            'customer' => ['name' => 'Jane Doe', 'email' => 'jane@example.com'],
            'product_lines' => [
                ['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500, 'total_unit_price' => 3000],
                ['name' => 'Gadget', 'quantity' => 1, 'unit_price' => 999, 'total_unit_price' => 999],
            ],
            'total_price' => 3999,
        ]]);
        $id = $response->json('data.id');
        self::assertIsString($id);
        self::assertTrue(Uuid::isValid($id));
        $response->assertLocation("/api/invoices/{$id}");
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('invoice_product_lines', 2);
    }

    public function testInvoiceCanBeCreatedWithAnEmptyListOfProductLines(): void
    {
        $this->postJson('/api/invoices', self::payload(lines: []))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.product_lines', [])
            ->assertJsonPath('data.total_price', 0);
    }

    public function testMissingProductLinesFieldCreatesAnEmptyDraft(): void
    {
        $this->postJson('/api/invoices', ['customer' => ['name' => 'Jane Doe', 'email' => 'jane@example.com']])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.product_lines', [])
            ->assertJsonPath('data.total_price', 0);
    }

    public function testAtMostOneHundredProductLinesAreAccepted(): void
    {
        $line = ['name' => 'Widget', 'quantity' => 1, 'unit_price' => 100];

        $this->postJson('/api/invoices', self::payload(lines: array_fill(0, 100, $line)))->assertCreated();

        $this->postJson('/api/invoices', self::payload(lines: array_fill(0, 101, $line)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_lines']);
    }

    /**
     * Raw JSON, because PHP decodes both {} and [] to an empty array: only a JSON array is a
     * list of product lines.
     */
    #[DataProvider('productLinesThatAreNotAJsonArray')]
    public function testProductLinesMustBeAJsonArray(string $productLines): void
    {
        $body = '{"customer":{"name":"Jane Doe","email":"jane@example.com"},"product_lines":'.$productLines.'}';

        $this->call('POST', '/api/invoices', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_lines']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /** @return iterable<string, array{string}> */
    public static function productLinesThatAreNotAJsonArray(): iterable
    {
        yield 'an empty object' => ['{}'];
        yield 'null' => ['null'];
        yield 'an object with index keys' => ['{"0":{"name":"Widget","quantity":1,"unit_price":100}}'];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadIsRejected(array $payload, string $invalidField): void
    {
        $this->postJson('/api/invoices', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$invalidField]);

        $this->assertDatabaseCount('invoices', 0);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): iterable
    {
        $line = static fn (array $overrides): array => [
            ...['name' => 'Widget', 'quantity' => 1, 'unit_price' => 100],
            ...$overrides,
        ];
        $aboveLimit = ProductLine::MAX_VALUE + 1;

        yield 'missing customer' => [['product_lines' => [$line([])]], 'customer'];
        yield 'blank customer name' => [self::payload(customer: ['name' => '  ', 'email' => 'jane@example.com']), 'customer.name'];
        yield 'invalid customer email' => [self::payload(customer: ['name' => 'Jane Doe', 'email' => 'jane.example.com']), 'customer.email'];
        yield 'product lines not a list' => [self::payload(lines: ['first' => $line([])]), 'product_lines'];
        yield 'line without a name' => [self::payload(lines: [['quantity' => 1, 'unit_price' => 100]]), 'product_lines.0.name'];
        yield 'zero quantity' => [self::payload(lines: [$line(['quantity' => 0])]), 'product_lines.0.quantity'];
        yield 'zero unit price' => [self::payload(lines: [$line(['unit_price' => 0])]), 'product_lines.0.unit_price'];
        yield 'negative quantity' => [self::payload(lines: [$line(['quantity' => -1])]), 'product_lines.0.quantity'];
        yield 'negative unit price' => [self::payload(lines: [$line(['unit_price' => -1])]), 'product_lines.0.unit_price'];
        yield 'quantity above the storage limit' => [self::payload(lines: [$line(['quantity' => $aboveLimit])]), 'product_lines.0.quantity'];
        yield 'unit price above the storage limit' => [self::payload(lines: [$line(['unit_price' => $aboveLimit])]), 'product_lines.0.unit_price'];
        yield 'fractional unit price' => [self::payload(lines: [$line(['unit_price' => 12.5])]), 'product_lines.0.unit_price'];
        yield 'quantity as a string' => [self::payload(lines: [$line(['quantity' => '2'])]), 'product_lines.0.quantity'];
    }

    public function testInvoiceMayBeCreatedWithAnExplicitDraftStatus(): void
    {
        $this->postJson('/api/invoices', [...self::payload(), 'status' => 'draft'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');
    }

    #[DataProvider('statusesOtherThanDraft')]
    public function testInvoiceCannotBeCreatedWithAnyOtherStatus(?string $status): void
    {
        $this->postJson('/api/invoices', [...self::payload(), 'status' => $status])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /** @return iterable<string, array{string|null}> */
    public static function statusesOtherThanDraft(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'sending' => ['sending'];
        yield 'sent-to-client' => ['sent-to-client'];
    }

    public function testInvoiceWhoseTotalWouldOverflowIsRejected(): void
    {
        $largest = ['name' => 'Widget', 'quantity' => ProductLine::MAX_VALUE, 'unit_price' => ProductLine::MAX_VALUE];

        $this->postJson('/api/invoices', self::payload(lines: [$largest, $largest, $largest]))
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertDatabaseCount('invoices', 0);
    }

    /**
     * @param  array<string, mixed>  $customer
     * @param  array<array-key, mixed>|null  $lines
     * @return array<string, mixed>
     */
    private static function payload(
        array $customer = ['name' => 'Jane Doe', 'email' => 'jane@example.com'],
        ?array $lines = null,
    ): array {
        return [
            'customer' => $customer,
            'product_lines' => $lines ?? [
                ['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500],
                ['name' => 'Gadget', 'quantity' => 1, 'unit_price' => 999],
            ],
        ];
    }
}
