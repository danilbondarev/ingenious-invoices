<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\ValueObjects;

use Modules\Invoices\Domain\Exceptions\InvalidProductLine;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductLineTest extends TestCase
{
    public function testLineTotalIsQuantityTimesUnitPrice(): void
    {
        $line = new ProductLine('Widget', 3, 1250);

        self::assertSame(3750, $line->total());
    }

    #[DataProvider('blankNames')]
    public function testLineWithBlankNameIsRejected(string $name): void
    {
        $this->expectException(InvalidProductLine::class);

        new ProductLine($name, 1, 100);
    }

    /** @return iterable<string, array{string}> */
    public static function blankNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
    }

    #[DataProvider('nonPositiveValues')]
    public function testLineWithNonPositiveQuantityOrUnitPriceIsRejected(int $quantity, int $unitPrice): void
    {
        $this->expectException(InvalidProductLine::class);

        new ProductLine('Widget', $quantity, $unitPrice);
    }

    /** @return iterable<string, array{int, int}> */
    public static function nonPositiveValues(): iterable
    {
        yield 'zero quantity' => [0, 100];
        yield 'zero unit price' => [1, 0];
        yield 'negative quantity' => [-1, 100];
        yield 'negative unit price' => [1, -1];
    }

    #[DataProvider('valuesAboveStorageLimit')]
    public function testLineValueAboveStorageLimitIsRejected(int $quantity, int $unitPrice): void
    {
        $this->expectException(InvalidProductLine::class);

        new ProductLine('Widget', $quantity, $unitPrice);
    }

    /** @return iterable<string, array{int, int}> */
    public static function valuesAboveStorageLimit(): iterable
    {
        yield 'quantity' => [ProductLine::MAX_VALUE + 1, 1];
        yield 'unit price' => [1, ProductLine::MAX_VALUE + 1];
    }

    public function testLineAtStorageLimitIsAcceptedAndItsTotalStaysAnInteger(): void
    {
        $line = new ProductLine('Widget', 2_147_483_647, 2_147_483_647);

        self::assertSame(4_611_686_014_132_420_609, $line->total());
    }
}
