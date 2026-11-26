<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Exceptions;

use Ramsey\Uuid\UuidInterface;
use RuntimeException;
use Throwable;

/** The notifier failed while sending; the cause is the previous exception (ADR-5). */
final class InvoiceDeliveryFailed extends RuntimeException
{
    public static function forInvoice(UuidInterface $id, Throwable $cause): self
    {
        return new self(sprintf('Notifying the customer of invoice %s failed.', $id->toString()), 0, $cause);
    }
}
