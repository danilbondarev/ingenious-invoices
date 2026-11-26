<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Repositories;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Ramsey\Uuid\UuidInterface;

interface InvoiceRepositoryInterface
{
    /** Stores a new invoice with its customer and product lines. */
    public function add(Invoice $invoice): void;

    /**
     * Reads the current stored state; two calls may differ (another request or the webhook may
     * have changed the status in between).
     *
     * @phpstan-impure
     */
    public function find(UuidInterface $id): ?Invoice;

    /**
     * Persists $invoice->status() only if the stored status is still $expected:
     * UPDATE … SET status = :to WHERE id = :id AND status = :expected (ADR-3).
     *
     * @return bool false when another process changed the status first (nothing was written)
     */
    public function changeStatus(Invoice $invoice, StatusEnum $expected): bool;
}
