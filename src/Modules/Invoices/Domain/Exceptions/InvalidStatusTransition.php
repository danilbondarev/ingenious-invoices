<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Ramsey\Uuid\UuidInterface;

/**
 * The message is written for API clients (it becomes the 409 body); the invoice id and both
 * statuses stay available as properties for logs.
 */
final class InvalidStatusTransition extends DomainException
{
    public function __construct(
        public readonly UuidInterface $invoiceId,
        public readonly StatusEnum $from,
        public readonly StatusEnum $to,
    ) {
        parent::__construct(match ($to) {
            StatusEnum::Sending => sprintf('Invoice is not a draft (status: %s)', $from->value),
            StatusEnum::SentToClient,
            StatusEnum::Draft => sprintf('Invoice is not being sent (status: %s)', $from->value),
        });
    }
}
