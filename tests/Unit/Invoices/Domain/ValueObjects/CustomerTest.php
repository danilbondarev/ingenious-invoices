<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidCustomer;
use Modules\Invoices\Domain\ValueObjects\Customer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomerTest extends TestCase
{
    public function testCustomerWithNameAndValidEmailIsAccepted(): void
    {
        $customer = new Customer('Jane Doe', 'jane@example.com');

        self::assertSame('Jane Doe', $customer->name);
        self::assertSame('jane@example.com', $customer->email);
    }

    #[DataProvider('blankNames')]
    public function testCustomerWithBlankNameIsRejected(string $name): void
    {
        $this->expectException(InvalidCustomer::class);

        new Customer($name, 'jane@example.com');
    }

    /** @return iterable<string, array{string}> */
    public static function blankNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ["  \t "];
    }

    #[DataProvider('invalidEmails')]
    public function testCustomerWithInvalidEmailIsRejected(string $email): void
    {
        $this->expectException(InvalidCustomer::class);

        new Customer('Jane Doe', $email);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEmails(): iterable
    {
        yield 'empty' => [''];
        yield 'no at sign' => ['jane.example.com'];
        yield 'no domain' => ['jane@'];
        yield 'surrounding spaces' => [' jane@example.com '];
    }
}
