<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application\Services;

use Modules\Invoices\Application\Services\ConfirmInvoiceDelivery;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;
use Tests\Doubles\Invoices\RecordingLogger;

/**
 * The delivery webhook is shared by every module and may be repeated, so none of these
 * situations may raise an exception (ADR-6): the provider would get a 500, and whether it
 * retries is provider-specific.
 */
final class ConfirmInvoiceDeliveryTest extends TestCase
{
    private InMemoryInvoiceRepository $invoices;

    private RecordingLogger $logger;

    private ConfirmInvoiceDelivery $confirmDelivery;

    protected function setUp(): void
    {
        $this->invoices = new InMemoryInvoiceRepository;
        $this->logger = new RecordingLogger;
        $this->confirmDelivery = new ConfirmInvoiceDelivery($this->invoices, $this->logger);
    }

    public function testConfirmationMovesSendingInvoiceToSentToClient(): void
    {
        $id = $this->storedInvoice(StatusEnum::Sending);

        $this->confirmDelivery->handle($id);

        self::assertSame(StatusEnum::SentToClient, $this->storedStatus($id));
    }

    /** F7. */
    public function testRepeatedConfirmationKeepsInvoiceSentToClient(): void
    {
        $id = $this->storedInvoice(StatusEnum::Sending);

        $this->confirmDelivery->handle($id);
        $this->confirmDelivery->handle($id);

        self::assertSame(StatusEnum::SentToClient, $this->storedStatus($id));
        self::assertSame([], $this->logger->recordsAt(LogLevel::WARNING));
    }

    /** F8. */
    public function testConfirmationForUnknownIdIsIgnored(): void
    {
        $id = Uuid::uuid4();

        $this->confirmDelivery->handle($id);

        self::assertCount(0, $this->invoices);
        $debug = $this->logger->recordsAt(LogLevel::DEBUG);
        self::assertCount(1, $debug);
        self::assertSame($id->toString(), $debug[0]['context']['invoice_id'] ?? null);
    }

    /** F9. */
    public function testConfirmationForDraftInvoiceIsIgnoredWithAWarning(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft);

        $this->confirmDelivery->handle($id);

        self::assertSame(StatusEnum::Draft, $this->storedStatus($id));
        $warnings = $this->logger->recordsAt(LogLevel::WARNING);
        self::assertCount(1, $warnings);
        self::assertSame($id->toString(), $warnings[0]['context']['invoice_id'] ?? null);
    }

    #[DataProvider('concurrentOutcomes')]
    public function testConfirmationThatLosesARaceKeepsTheConcurrentOutcome(StatusEnum $concurrentStatus): void
    {
        $id = $this->storedInvoice(StatusEnum::Sending);
        $this->invoices->beforeNextStatusChange(
            fn () => $this->invoices->changeStatusConcurrently($id, $concurrentStatus),
        );

        $this->confirmDelivery->handle($id);

        self::assertSame($concurrentStatus, $this->storedStatus($id));
        self::assertCount(1, $this->logger->recordsAt(LogLevel::WARNING));
    }

    /** @return iterable<string, array{StatusEnum}> */
    public static function concurrentOutcomes(): iterable
    {
        yield 'a repeated confirmation won' => [StatusEnum::SentToClient];
        yield 'the failed send was reverted to draft' => [StatusEnum::Draft];
    }

    private function storedInvoice(StatusEnum $status): UuidInterface
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            $status,
            new Customer('Jane Doe', 'jane@example.com'),
            new ProductLine('Widget', 1, 100),
        );
        $this->invoices->add($invoice);

        return $invoice->id();
    }

    private function storedStatus(UuidInterface $id): ?StatusEnum
    {
        return $this->invoices->find($id)?->status();
    }
}
