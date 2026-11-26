<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application\Services;

use Modules\Invoices\Application\Services\CreateInvoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidCustomer;
use Modules\Invoices\Domain\Exceptions\InvalidProductLine;
use Modules\Invoices\Domain\Exceptions\InvoiceTotalOverflow;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;

final class CreateInvoiceTest extends TestCase
{
    private InMemoryInvoiceRepository $invoices;

    private CreateInvoice $createInvoice;

    protected function setUp(): void
    {
        $this->invoices = new InMemoryInvoiceRepository;
        $this->createInvoice = new CreateInvoice($this->invoices);
    }

    public function testCreatedInvoiceIsStoredAsDraftWithItsCustomerAndLines(): void
    {
        $invoice = $this->createInvoice->handle('Jane Doe', 'jane@example.com', [
            ['name' => 'Widget', 'quantity' => 2, 'unitPrice' => 1500],
            ['name' => 'Gadget', 'quantity' => 1, 'unitPrice' => 999],
        ]);

        $stored = $this->invoices->find($invoice->id());
        self::assertNotNull($stored);
        self::assertSame(StatusEnum::Draft, $stored->status());
        self::assertEquals(new Customer('Jane Doe', 'jane@example.com'), $stored->customer());
        self::assertEquals(
            [new ProductLine('Widget', 2, 1500), new ProductLine('Gadget', 1, 999)],
            $stored->productLines(),
        );
    }

    public function testInvoiceCanBeCreatedWithoutProductLines(): void
    {
        $invoice = $this->createInvoice->handle('Jane Doe', 'jane@example.com', []);

        $stored = $this->invoices->find($invoice->id());
        self::assertNotNull($stored);
        self::assertSame(StatusEnum::Draft, $stored->status());
        self::assertSame([], $stored->productLines());
    }

    /**
     * @param  list<array{name: string, quantity: int, unitPrice: int}>  $lines
     * @param  class-string<\Throwable>  $expected
     */
    #[DataProvider('invalidInvoices')]
    public function testInvalidInvoiceIsRejectedAndNothingIsStored(
        string $customerName,
        string $customerEmail,
        array $lines,
        string $expected,
    ): void {
        try {
            $this->createInvoice->handle($customerName, $customerEmail, $lines);
            self::fail('Expected the invoice to be rejected.');
        } catch (InvalidCustomer|InvalidProductLine|InvoiceTotalOverflow $e) {
            self::assertInstanceOf($expected, $e);
        }

        self::assertCount(0, $this->invoices);
    }

    /** @return iterable<string, array{string, string, list<array{name: string, quantity: int, unitPrice: int}>, class-string<\Throwable>}> */
    public static function invalidInvoices(): iterable
    {
        $line = ['name' => 'Widget', 'quantity' => 1, 'unitPrice' => 100];
        $largest = ['name' => 'Widget', 'quantity' => ProductLine::MAX_VALUE, 'unitPrice' => ProductLine::MAX_VALUE];

        yield 'blank customer name' => ['  ', 'jane@example.com', [$line], InvalidCustomer::class];
        yield 'invalid customer email' => ['Jane Doe', 'jane.example.com', [$line], InvalidCustomer::class];
        yield 'negative quantity' => [
            'Jane Doe',
            'jane@example.com',
            [['name' => 'Widget', 'quantity' => -1, 'unitPrice' => 100]],
            InvalidProductLine::class,
        ];
        yield 'total above the largest integer' => [
            'Jane Doe',
            'jane@example.com',
            [$largest, $largest, $largest],
            InvoiceTotalOverflow::class,
        ];
    }
}
