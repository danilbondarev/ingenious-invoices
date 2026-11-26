<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Exceptions;

use Ramsey\Uuid\UuidInterface;
use RuntimeException;

/** Another request changed the invoice's status first; nothing was written (ADR-3). */
final class ConcurrentInvoiceUpdate extends RuntimeException
{
    public static function forInvoice(UuidInterface $id): self
    {
        return new self(sprintf('Invoice %s was changed by another request; nothing was done.', $id->toString()));
    }
}
