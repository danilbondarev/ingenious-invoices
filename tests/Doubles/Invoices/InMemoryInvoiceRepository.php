<?php

declare(strict_types=1);

namespace Tests\Doubles\Invoices;

use Closure;
use Countable;
use LogicException;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Ramsey\Uuid\UuidInterface;

/**
 * Stand-in for EloquentInvoiceRepository. It keeps snapshots, never the caller's objects, so an
 * aggregate changed in memory is only persisted through changeStatus(), as with the database.
 * InvoiceRepositoryContractTestCase pins its semantics to the Eloquent implementation.
 */
final class InMemoryInvoiceRepository implements Countable, InvoiceRepositoryInterface
{
    /** @var array<string, Invoice> */
    private array $invoices = [];

    /** @var (Closure(): mixed)|null */
    private ?Closure $beforeNextStatusChange = null;

    /** @var (Closure(): mixed)|null */
    private ?Closure $beforeNextFind = null;

    public function add(Invoice $invoice): void
    {
        $this->invoices[$invoice->id()->toString()] = clone $invoice;
    }

    public function find(UuidInterface $id): ?Invoice
    {
        $work = $this->beforeNextFind;
        $this->beforeNextFind = null;

        if ($work !== null) {
            $work();
        }

        $stored = $this->invoices[$id->toString()] ?? null;

        return $stored === null ? null : clone $stored;
    }

    public function changeStatus(Invoice $invoice, StatusEnum $expected): bool
    {
        $concurrentWork = $this->beforeNextStatusChange;
        $this->beforeNextStatusChange = null;

        if ($concurrentWork !== null) {
            $concurrentWork();
        }

        $stored = $this->invoices[$invoice->id()->toString()] ?? null;

        if ($stored === null || $stored->status() !== $expected) {
            return false;
        }

        $this->store($stored, $invoice->status());

        return true;
    }

    /** Simulates another process committing a status change between a read and a write. */
    public function changeStatusConcurrently(UuidInterface $id, StatusEnum $status): void
    {
        $stored = $this->invoices[$id->toString()]
            ?? throw new LogicException("Invoice {$id->toString()} is not stored.");

        $this->store($stored, $status);
    }

    /**
     * Runs $concurrentWork once, right before the next changeStatus() compares: another request
     * that read the same invoice gets to commit first.
     *
     * @param  Closure(): mixed  $concurrentWork
     */
    public function beforeNextStatusChange(Closure $concurrentWork): void
    {
        $this->beforeNextStatusChange = $concurrentWork;
    }

    /**
     * Runs $work once, right before the next find(): for example a read that fails.
     *
     * @param  Closure(): mixed  $work
     */
    public function beforeNextFind(Closure $work): void
    {
        $this->beforeNextFind = $work;
    }

    public function count(): int
    {
        return count($this->invoices);
    }

    private function store(Invoice $invoice, StatusEnum $status): void
    {
        $this->invoices[$invoice->id()->toString()] = Invoice::reconstitute(
            $invoice->id(),
            $status,
            $invoice->customer(),
            ...$invoice->productLines(),
        );
    }
}
