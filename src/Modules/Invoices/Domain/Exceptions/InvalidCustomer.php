<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;

final class InvalidCustomer extends DomainException
{
    public static function blankName(): self
    {
        return new self('Customer name must not be blank.');
    }

    public static function invalidEmail(string $email): self
    {
        return new self(sprintf('Customer email "%s" is not a valid email address.', $email));
    }
}
