<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\ProductLine;

/** The invoice representation of DESIGN.md §6. Totals come from the domain; none are stored. */
final class InvoiceResource extends JsonResource
{
    public function __construct(
        private readonly Invoice $invoice,
    ) {
        parent::__construct($invoice);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->invoice->id()->toString(),
            'status' => $this->invoice->status()->value,
            'customer' => [
                'name' => $this->invoice->customer()->name,
                'email' => $this->invoice->customer()->email,
            ],
            'product_lines' => array_map(
                static fn (ProductLine $line): array => [
                    'name' => $line->name,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unitPrice,
                    'total_unit_price' => $line->total(),
                ],
                $this->invoice->productLines(),
            ),
            'total_price' => $this->invoice->totalPrice(),
        ];
    }
}
