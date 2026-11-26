<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application\Services;

use Modules\Invoices\Application\Exceptions\InvoiceNotFound;
use Modules\Invoices\Application\Services\GetInvoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;

final class GetInvoiceTest extends TestCase
{
    private InMemoryInvoiceRepository $invoices;

    private GetInvoice $getInvoice;

    protected function setUp(): void
    {
        $this->invoices = new InMemoryInvoiceRepository;
        $this->getInvoice = new GetInvoice($this->invoices);
    }

    public function testStoredInvoiceIsReturned(): void
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            StatusEnum::Sending,
            new Customer('Jane Doe', 'jane@example.com'),
            new ProductLine('Widget', 2, 500),
        );
        $this->invoices->add($invoice);

        $found = $this->getInvoice->handle($invoice->id());

        self::assertTrue($invoice->id()->equals($found->id()));
        self::assertSame(StatusEnum::Sending, $found->status());
        self::assertSame(1000, $found->totalPrice());
    }

    /** F10. */
    public function testUnknownInvoiceIsNotFound(): void
    {
        $this->expectException(InvoiceNotFound::class);

        $this->getInvoice->handle(Uuid::uuid4());
    }
}
