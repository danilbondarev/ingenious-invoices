<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Invoices\Domain\Enums\StatusEnum;

/**
 * Persistence detail of EloquentInvoiceRepository (ADR-8); never used outside Infrastructure.
 * Holds no behaviour: the aggregate is Modules\Invoices\Domain\Models\Invoice.
 */
final class InvoiceModel extends Model
{
    public $incrementing = false;

    protected $table = 'invoices';

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = ['id', 'customer_name', 'customer_email', 'status'];

    /**
     * Line ids are UUIDv7 generated in insertion order (see EloquentInvoiceRepository::add()),
     * so ordering by id returns the lines in the order they were added. The table has no
     * position column.
     *
     * @return HasMany<ProductLineModel, $this>
     */
    public function productLines(): HasMany
    {
        return $this->hasMany(ProductLineModel::class, 'invoice_id')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => StatusEnum::class,
        ];
    }
}
