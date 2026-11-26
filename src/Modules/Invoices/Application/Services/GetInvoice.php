<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Services;

use Modules\Invoices\Application\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Ramsey\Uuid\UuidInterface;

final readonly class GetInvoice
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
    ) {}

    /** @throws InvoiceNotFound */
    public function handle(UuidInterface $invoiceId): Invoice
    {
        return $this->invoices->find($invoiceId) ?? throw InvoiceNotFound::withId($invoiceId);
    }
}
