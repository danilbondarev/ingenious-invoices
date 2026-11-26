<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Services;

use Modules\Invoices\Domain\Exceptions\InvalidCustomer;
use Modules\Invoices\Domain\Exceptions\InvalidProductLine;
use Modules\Invoices\Domain\Exceptions\InvoiceTotalOverflow;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Ramsey\Uuid\Uuid;

final readonly class CreateInvoice
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
    ) {}

    /**
     * Creates a draft invoice; the id is generated here, not by the client or the database.
     *
     * @param  list<array{name: string, quantity: int, unitPrice: int}>  $productLines
     *
     * @throws InvalidCustomer
     * @throws InvalidProductLine
     * @throws InvoiceTotalOverflow
     */
    public function handle(string $customerName, string $customerEmail, array $productLines): Invoice
    {
        $invoice = Invoice::create(
            Uuid::uuid4(),
            new Customer($customerName, $customerEmail),
            ...array_map(
                static fn (array $line): ProductLine => new ProductLine(
                    $line['name'],
                    $line['quantity'],
                    $line['unitPrice'],
                ),
                $productLines,
            ),
        );

        $this->invoices->add($invoice);

        return $invoice;
    }
}
