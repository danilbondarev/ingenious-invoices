<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Exceptions;

use Ramsey\Uuid\UuidInterface;
use RuntimeException;

final class InvoiceNotFound extends RuntimeException
{
    public static function withId(UuidInterface $id): self
    {
        return new self(sprintf('Invoice %s was not found.', $id->toString()));
    }
}
