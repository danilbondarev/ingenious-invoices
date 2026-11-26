<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Models;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceTotalOverflow;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Ramsey\Uuid\UuidInterface;

/**
 * Aggregate root. Customer and product lines are fixed at creation; only the status changes,
 * and only along the state machine in DESIGN.md §4. Persisting a status change is the
 * repository's compare-and-set (ADR-3).
 */
final class Invoice
{
    /** @var list<ProductLine> */
    private readonly array $productLines;

    /** @throws InvoiceTotalOverflow */
    private function __construct(
        private readonly UuidInterface $id,
        private StatusEnum $status,
        private readonly Customer $customer,
        ProductLine ...$productLines,
    ) {
        $this->productLines = array_values($productLines);
        $this->assertTotalFitsInInteger();
    }

    /** @throws InvoiceTotalOverflow */
    public static function create(UuidInterface $id, Customer $customer, ProductLine ...$productLines): self
    {
        return new self($id, StatusEnum::Draft, $customer, ...$productLines);
    }

    /** Rebuilds an invoice from storage, keeping its persisted status. */
    public static function reconstitute(
        UuidInterface $id,
        StatusEnum $status,
        Customer $customer,
        ProductLine ...$productLines,
    ): self {
        return new self($id, $status, $customer, ...$productLines);
    }

    /**
     * Status is checked before content, so a non-draft invoice is reported as a conflict even
     * if it would also not be sendable.
     *
     * @throws InvalidStatusTransition when the invoice is not a draft
     * @throws InvoiceCannotBeSent when it has no product lines (every line is positive by construction)
     */
    public function markAsSending(): void
    {
        $this->assertCanTransitionTo(StatusEnum::Sending);
        $this->assertSendable();

        $this->status = StatusEnum::Sending;
    }

    /**
     * Confirming delivery twice is a no-op (ADR-6).
     *
     * @throws InvalidStatusTransition when the invoice is still a draft
     */
    public function markAsSentToClient(): void
    {
        if ($this->status === StatusEnum::SentToClient) {
            return;
        }

        $this->assertCanTransitionTo(StatusEnum::SentToClient);

        $this->status = StatusEnum::SentToClient;
    }

    /**
     * Compensation after a failed notifier call (ADR-5).
     *
     * @throws InvalidStatusTransition when the invoice is not sending
     */
    public function revertToDraft(): void
    {
        $this->assertCanTransitionTo(StatusEnum::Draft);

        $this->status = StatusEnum::Draft;
    }

    public function id(): UuidInterface
    {
        return $this->id;
    }

    public function status(): StatusEnum
    {
        return $this->status;
    }

    public function customer(): Customer
    {
        return $this->customer;
    }

    /** @return list<ProductLine> */
    public function productLines(): array
    {
        return $this->productLines;
    }

    public function totalPrice(): int
    {
        $total = 0;

        foreach ($this->productLines as $line) {
            $total += $line->total();
        }

        return $total;
    }

    private function assertCanTransitionTo(StatusEnum $to): void
    {
        if (! $this->status->canTransitionTo($to)) {
            throw new InvalidStatusTransition($this->id, $this->status, $to);
        }
    }

    private function assertSendable(): void
    {
        if ($this->productLines === []) {
            throw InvoiceCannotBeSent::withoutProductLines($this->id);
        }
    }

    private function assertTotalFitsInInteger(): void
    {
        $total = 0;

        foreach ($this->productLines as $line) {
            if ($line->total() > PHP_INT_MAX - $total) {
                throw InvoiceTotalOverflow::forInvoice($this->id);
            }

            $total += $line->total();
        }
    }
}
