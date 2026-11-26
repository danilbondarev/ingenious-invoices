<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\Models;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceTotalOverflow;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class InvoiceTest extends TestCase
{
    public function testNewInvoiceStartsInDraft(): void
    {
        $invoice = self::draft(self::line(1, 100));

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    public function testInvoiceCanBeCreatedWithoutProductLines(): void
    {
        $invoice = self::draft();

        self::assertSame([], $invoice->productLines());
        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    public function testCreatedInvoiceKeepsItsIdentityCustomerAndLines(): void
    {
        $id = Uuid::uuid4();
        $customer = new Customer('Jane Doe', 'jane@example.com');
        $first = self::line(1, 100);
        $second = self::line(2, 300);

        $invoice = Invoice::create($id, $customer, $first, $second);

        self::assertTrue($id->equals($invoice->id()));
        self::assertSame($customer, $invoice->customer());
        self::assertSame([$first, $second], $invoice->productLines());
    }

    public function testTotalPriceIsSumOfLineTotals(): void
    {
        $invoice = self::draft(self::line(2, 1500), self::line(3, 200), self::line(1, 999));

        self::assertSame(4599, $invoice->totalPrice());
    }

    public function testTotalPriceOfInvoiceWithoutLinesIsZero(): void
    {
        self::assertSame(0, self::draft()->totalPrice());
    }

    public function testInvoiceWithLargestRepresentableTotalIsAccepted(): void
    {
        $max = ProductLine::MAX_VALUE;

        $invoice = self::draft(self::line($max, $max), self::line($max, $max));

        self::assertSame(9_223_372_028_264_841_218, $invoice->totalPrice());
    }

    public function testInvoiceWhoseTotalWouldOverflowIsRejected(): void
    {
        $max = ProductLine::MAX_VALUE;

        $this->expectException(InvoiceTotalOverflow::class);

        self::draft(self::line($max, $max), self::line($max, $max), self::line($max, $max));
    }

    public function testDraftWithPositiveLinesCanBeMarkedAsSending(): void
    {
        $invoice = self::draft(self::line(1, 100), self::line(5, 20));

        $invoice->markAsSending();

        self::assertSame(StatusEnum::Sending, $invoice->status());
    }

    public function testSendingInvoiceWithoutLinesIsRejected(): void
    {
        $invoice = self::draft();

        $this->expectException(InvoiceCannotBeSent::class);

        $invoice->markAsSending();
    }

    public function testRejectedSendLeavesInvoiceInDraft(): void
    {
        $invoice = self::draft();

        try {
            $invoice->markAsSending();
            self::fail('Expected the invoice to be rejected as not sendable.');
        } catch (InvoiceCannotBeSent) {
        }

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    #[DataProvider('statusesOtherThanDraft')]
    public function testInvoiceNotInDraftCannotBeMarkedAsSending(StatusEnum $status): void
    {
        $invoice = self::restored($status, self::line(1, 100));

        try {
            $invoice->markAsSending();
            self::fail('Expected the transition to be rejected.');
        } catch (InvalidStatusTransition) {
        }

        self::assertSame($status, $invoice->status());
    }

    /** @return iterable<string, array{StatusEnum}> */
    public static function statusesOtherThanDraft(): iterable
    {
        yield 'sending' => [StatusEnum::Sending];
        yield 'sent-to-client' => [StatusEnum::SentToClient];
    }

    public function testStatusIsCheckedBeforeSendability(): void
    {
        $invoice = self::restored(StatusEnum::Sending);

        $this->expectException(InvalidStatusTransition::class);

        $invoice->markAsSending();
    }

    public function testSendingInvoiceCanBeMarkedAsSentToClient(): void
    {
        $invoice = self::restored(StatusEnum::Sending, self::line(1, 100));

        $invoice->markAsSentToClient();

        self::assertSame(StatusEnum::SentToClient, $invoice->status());
    }

    public function testMarkingDeliveredInvoiceAsSentToClientAgainChangesNothing(): void
    {
        $invoice = self::restored(StatusEnum::SentToClient, self::line(1, 100));

        $invoice->markAsSentToClient();

        self::assertSame(StatusEnum::SentToClient, $invoice->status());
    }

    public function testDraftInvoiceCannotBeMarkedAsSentToClient(): void
    {
        $invoice = self::draft(self::line(1, 100));

        try {
            $invoice->markAsSentToClient();
            self::fail('Expected the transition to be rejected.');
        } catch (InvalidStatusTransition $e) {
            self::assertSame(StatusEnum::Draft, $e->from);
            self::assertSame(StatusEnum::SentToClient, $e->to);
        }

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    public function testSendingInvoiceCanBeRevertedToDraft(): void
    {
        $invoice = self::restored(StatusEnum::Sending, self::line(1, 100));

        $invoice->revertToDraft();

        self::assertSame(StatusEnum::Draft, $invoice->status());
    }

    #[DataProvider('statusesOtherThanSending')]
    public function testOnlySendingInvoiceCanBeRevertedToDraft(StatusEnum $status): void
    {
        $invoice = self::restored($status, self::line(1, 100));

        try {
            $invoice->revertToDraft();
            self::fail('Expected the transition to be rejected.');
        } catch (InvalidStatusTransition) {
        }

        self::assertSame($status, $invoice->status());
    }

    /** @return iterable<string, array{StatusEnum}> */
    public static function statusesOtherThanSending(): iterable
    {
        yield 'draft' => [StatusEnum::Draft];
        yield 'sent-to-client' => [StatusEnum::SentToClient];
    }

    public function testRestoredInvoiceKeepsItsPersistedState(): void
    {
        $id = Uuid::uuid4();
        $customer = new Customer('Jane Doe', 'jane@example.com');
        $line = self::line(4, 25);

        $invoice = Invoice::reconstitute($id, StatusEnum::SentToClient, $customer, $line);

        self::assertTrue($id->equals($invoice->id()));
        self::assertSame(StatusEnum::SentToClient, $invoice->status());
        self::assertSame($customer, $invoice->customer());
        self::assertSame([$line], $invoice->productLines());
        self::assertSame(100, $invoice->totalPrice());
    }

    private static function draft(ProductLine ...$lines): Invoice
    {
        return Invoice::create(Uuid::uuid4(), self::customer(), ...$lines);
    }

    private static function restored(StatusEnum $status, ProductLine ...$lines): Invoice
    {
        return Invoice::reconstitute(Uuid::uuid4(), $status, self::customer(), ...$lines);
    }

    private static function customer(): Customer
    {
        return new Customer('Jane Doe', 'jane@example.com');
    }

    private static function line(int $quantity, int $unitPrice): ProductLine
    {
        return new ProductLine('Widget', $quantity, $unitPrice);
    }
}
