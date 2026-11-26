<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final readonly class EloquentInvoiceRepository implements InvoiceRepositoryInterface
{
    public function add(Invoice $invoice): void
    {
        $query = InvoiceModel::query();

        // The transaction runs on the query's own connection; the invoice created through that
        // query and its lines (related models inherit the parent's connection) write on it too.
        $query->getConnection()->transaction(static function () use ($query, $invoice): void {
            $model = $query->create([
                'id' => $invoice->id()->toString(),
                'customer_name' => $invoice->customer()->name,
                'customer_email' => $invoice->customer()->email,
                'status' => $invoice->status(),
            ]);

            foreach ($invoice->productLines() as $line) {
                $model->productLines()->create([
                    // UUIDv7 is monotonic within a process, so line ids sort in insertion order.
                    'id' => Uuid::uuid7()->toString(),
                    'name' => $line->name,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unitPrice,
                ]);
            }
        });
    }

    public function find(UuidInterface $id): ?Invoice
    {
        $model = InvoiceModel::query()->with('productLines')->find($id->toString());

        if ($model === null) {
            return null;
        }

        return Invoice::reconstitute(
            $id,
            $model->status,
            new Customer($model->customer_name, $model->customer_email),
            ...array_map(
                static fn (ProductLineModel $line): ProductLine => new ProductLine(
                    $line->name,
                    $line->quantity,
                    $line->unit_price,
                ),
                $model->productLines->all(),
            ),
        );
    }

    /**
     * One conditional UPDATE: the WHERE clause is the compare, the SET is the swap (ADR-3).
     * There is no read before the write, so two concurrent callers cannot both succeed.
     */
    public function changeStatus(Invoice $invoice, StatusEnum $expected): bool
    {
        $updated = InvoiceModel::query()
            ->whereKey($invoice->id()->toString())
            ->where('status', $expected->value)
            ->update(['status' => $invoice->status()->value]);

        return $updated === 1;
    }
}
