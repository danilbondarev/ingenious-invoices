<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidProductLine;

/**
 * Quantity and unit price (minor units) are positive integers, as the README requires for every
 * line. Both are capped at the 32-bit `integer` column limit (ADR-2), so a line total always fits
 * in a PHP int.
 */
final readonly class ProductLine
{
    public const int MAX_VALUE = 2_147_483_647;

    /** @throws InvalidProductLine */
    public function __construct(
        public string $name,
        public int $quantity,
        public int $unitPrice,
    ) {
        if (trim($name) === '') {
            throw InvalidProductLine::blankName();
        }

        self::assertWithinRange('quantity', $quantity);
        self::assertWithinRange('unit price', $unitPrice);
    }

    public function total(): int
    {
        return $this->quantity * $this->unitPrice;
    }

    private static function assertWithinRange(string $field, int $value): void
    {
        if ($value < 1) {
            throw InvalidProductLine::notPositive($field, $value);
        }

        if ($value > self::MAX_VALUE) {
            throw InvalidProductLine::aboveLimit($field, $value, self::MAX_VALUE);
        }
    }
}
