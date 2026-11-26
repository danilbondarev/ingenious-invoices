<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;
use Ramsey\Uuid\UuidInterface;

final class InvoiceTotalOverflow extends DomainException
{
    public static function forInvoice(UuidInterface $invoiceId): self
    {
        return new self(sprintf(
            'The total price of invoice %s would exceed the largest supported amount (%d).',
            $invoiceId->toString(),
            PHP_INT_MAX,
        ));
    }
}
