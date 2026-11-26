<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Model;

/** Persistence detail of EloquentInvoiceRepository (ADR-8); never used outside Infrastructure. */
final class ProductLineModel extends Model
{
    public $incrementing = false;

    protected $table = 'invoice_product_lines';

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = ['id', 'name', 'quantity', 'unit_price'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
        ];
    }
}
