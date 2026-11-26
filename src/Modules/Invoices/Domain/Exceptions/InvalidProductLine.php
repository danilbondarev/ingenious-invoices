<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;

final class InvalidProductLine extends DomainException
{
    public static function blankName(): self
    {
        return new self('Product name must not be blank.');
    }

    public static function notPositive(string $field, int $value): self
    {
        return new self(sprintf('Product line %s must be at least 1, got %d.', $field, $value));
    }

    public static function aboveLimit(string $field, int $value, int $limit): self
    {
        return new self(sprintf('Product line %s must not exceed %d, got %d.', $field, $limit, $value));
    }
}
