<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;
use Ramsey\Uuid\UuidInterface;

final class InvoiceCannotBeSent extends DomainException
{
    public static function withoutProductLines(UuidInterface $invoiceId): self
    {
        return new self(sprintf('Invoice %s has no product lines.', $invoiceId->toString()));
    }
}
