<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Invoices\Domain\ValueObjects\ProductLine;

/**
 * Input shape and readable 422 messages only. The domain enforces the same rules again
 * (non-blank names, FILTER_VALIDATE_EMAIL, 1..ProductLine::MAX_VALUE); these rules mirror them.
 */
final class CreateInvoiceRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $amount = ['required', 'integer:strict', 'min:1', 'max:'.ProductLine::MAX_VALUE];

        return [
            // Invoices are only ever created as drafts: "draft" may be stated, anything else is an error.
            'status' => ['sometimes', 'in:draft'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.email' => ['required', 'string', 'max:255', 'email:filter'],
            // Optional: a missing field creates a draft without lines (productLines() returns []).
            'product_lines' => ['sometimes', 'list', 'max:100'],
            'product_lines.*' => ['array'],
            'product_lines.*.name' => ['required', 'string', 'max:255'],
            'product_lines.*.quantity' => $amount,
            'product_lines.*.unit_price' => $amount,
        ];
    }

    /**
     * PHP decodes both JSON {} and [] to an empty array, so "list" alone would accept an object.
     * Only a JSON array is a list of product lines.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = json_decode($this->getContent());

                if (is_object($body) && isset($body->product_lines) && is_object($body->product_lines)) {
                    $validator->errors()->add('product_lines', 'The product lines field must be a list.');
                }
            },
        ];
    }

    public function customerName(): string
    {
        return $this->string('customer.name')->toString();
    }

    public function customerEmail(): string
    {
        return $this->string('customer.email')->toString();
    }

    /** @return list<array{name: string, quantity: int, unitPrice: int}> */
    public function productLines(): array
    {
        /** @var list<array{name: string, quantity: int, unit_price: int}> $lines guaranteed by rules() */
        $lines = $this->validated('product_lines', []);

        return array_map(
            static fn (array $line): array => [
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unitPrice' => $line['unit_price'],
            ],
            $lines,
        );
    }
}
