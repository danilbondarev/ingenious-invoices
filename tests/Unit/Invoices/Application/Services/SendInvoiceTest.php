<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application\Services;

use Modules\Invoices\Application\Exceptions\ConcurrentInvoiceUpdate;
use Modules\Invoices\Application\Exceptions\InvoiceDeliveryFailed;
use Modules\Invoices\Application\Exceptions\InvoiceNotFound;
use Modules\Invoices\Application\Services\ConfirmInvoiceDelivery;
use Modules\Invoices\Application\Services\SendInvoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use RuntimeException;
use Tests\Doubles\Invoices\FakeInvoiceNotifier;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;
use Tests\Doubles\Invoices\RecordingLogger;

final class SendInvoiceTest extends TestCase
{
    private InMemoryInvoiceRepository $invoices;

    private FakeInvoiceNotifier $notifier;

    private RecordingLogger $logger;

    private SendInvoice $sendInvoice;

    protected function setUp(): void
    {
        $this->invoices = new InMemoryInvoiceRepository;
        $this->notifier = new FakeInvoiceNotifier;
        $this->logger = new RecordingLogger;
        $this->sendInvoice = new SendInvoice($this->invoices, $this->notifier, $this->logger);
    }

    public function testSendingDraftNotifiesCustomerOnceAndLeavesInvoiceSending(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(2, 500));

        $sent = $this->sendInvoice->handle($id);

        self::assertSame(StatusEnum::Sending, $sent->status());
        self::assertSame(StatusEnum::Sending, $this->storedStatus($id));
        self::assertCount(1, $this->notifier->notifiedInvoices());
        self::assertTrue($id->equals($this->notifier->notifiedInvoices()[0]->id()));
    }

    /** F1 (DESIGN.md §7). */
    public function testInvoiceWithoutLinesIsRejectedWithoutNotifying(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft);

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the invoice to be rejected as not sendable.');
        } catch (InvoiceCannotBeSent) {
        }

        self::assertSame(StatusEnum::Draft, $this->storedStatus($id));
        self::assertSame([], $this->notifier->notifiedInvoices());
    }

    /** F3. */
    #[DataProvider('statusesOtherThanDraft')]
    public function testInvoiceNotInDraftIsRejectedWithoutNotifying(StatusEnum $status): void
    {
        $id = $this->storedInvoice($status, self::line(1, 100));

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to be rejected.');
        } catch (InvalidStatusTransition) {
        }

        self::assertSame($status, $this->storedStatus($id));
        self::assertSame([], $this->notifier->notifiedInvoices());
    }

    /** @return iterable<string, array{StatusEnum}> */
    public static function statusesOtherThanDraft(): iterable
    {
        yield 'sending' => [StatusEnum::Sending];
        yield 'sent-to-client' => [StatusEnum::SentToClient];
    }

    /** F4: another request committed between this one's read and its compare-and-set. */
    public function testSendThatLosesTheRaceIsRejectedWithoutNotifying(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $this->invoices->beforeNextStatusChange(
            fn () => $this->invoices->changeStatusConcurrently($id, StatusEnum::Sending),
        );

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to lose the race.');
        } catch (ConcurrentInvoiceUpdate) {
        }

        self::assertSame([], $this->notifier->notifiedInvoices());
        self::assertSame(StatusEnum::Sending, $this->storedStatus($id));
    }

    /** F4: both requests read the draft; the one that commits first wins. */
    public function testOfTwoInterleavedSendsExactlyOneNotifiesTheCustomer(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $this->invoices->beforeNextStatusChange(fn () => $this->sendInvoice->handle($id));

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the second send to lose the race.');
        } catch (ConcurrentInvoiceUpdate) {
        }

        self::assertCount(1, $this->notifier->notifiedInvoices());
        self::assertSame(StatusEnum::Sending, $this->storedStatus($id));
    }

    /** F5. */
    public function testFailedNotificationRevertsInvoiceToDraftAndIsLogged(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $failure = new RuntimeException('Mail provider unavailable');
        $this->notifier->failWith($failure);

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to fail.');
        } catch (InvoiceDeliveryFailed $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame(StatusEnum::Draft, $this->storedStatus($id));
        $errors = $this->logger->recordsAt(LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertSame($id->toString(), $errors[0]['context']['invoice_id'] ?? null);
        self::assertSame($failure, $errors[0]['context']['exception'] ?? null);
    }

    /** F6: the provider delivered and called the webhook, then notify() still failed. */
    public function testInvoiceDeliveredBeforeTheNotifierFailsIsReportedAsSent(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $confirmDelivery = new ConfirmInvoiceDelivery($this->invoices, $this->logger);
        $this->notifier->whileNotifying(
            static fn (Invoice $invoice) => $confirmDelivery->handle($invoice->id()),
        );
        $failure = new RuntimeException('Provider timed out after delivering');
        $this->notifier->failWith($failure);

        $sent = $this->sendInvoice->handle($id);

        self::assertSame(StatusEnum::SentToClient, $sent->status());
        self::assertSame(StatusEnum::SentToClient, $this->storedStatus($id));
        self::assertSame([], $this->logger->recordsAt(LogLevel::ERROR));
        $warnings = $this->logger->recordsAt(LogLevel::WARNING);
        self::assertCount(1, $warnings);
        self::assertSame($id->toString(), $warnings[0]['context']['invoice_id'] ?? null);
        self::assertSame($failure, $warnings[0]['context']['exception'] ?? null);
    }

    /**
     * A lost revert should mean the webhook confirmed delivery; the re-read status is checked
     * instead of assumed, and anything else reports the original notifier failure.
     */
    public function testLostRevertWithoutConfirmedDeliveryReportsTheNotifierFailure(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $failure = new RuntimeException('Mail provider unavailable');
        $this->notifier->whileNotifying(
            fn () => $this->invoices->changeStatusConcurrently($id, StatusEnum::Draft),
        );
        $this->notifier->failWith($failure);

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to fail.');
        } catch (InvoiceDeliveryFailed $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame(StatusEnum::Draft, $this->storedStatus($id));
        self::assertSame([], $this->logger->recordsAt(LogLevel::WARNING));
        $errors = $this->logger->recordsAt(LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertSame($id->toString(), $errors[0]['context']['invoice_id'] ?? null);
        self::assertSame('draft', $errors[0]['context']['status'] ?? null);
    }

    /** F12: the notifier failed and reverting to draft failed too (e.g. the database is down). */
    public function testFailedRevertIsLoggedAsCriticalAndTheNotifierFailureIsReported(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $notifierFailure = new RuntimeException('Mail provider unavailable');
        $databaseFailure = new RuntimeException('Database unavailable');
        $this->notifier->whileNotifying(
            fn () => $this->invoices->beforeNextStatusChange(static fn (): never => throw $databaseFailure),
        );
        $this->notifier->failWith($notifierFailure);

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to fail.');
        } catch (InvoiceDeliveryFailed $e) {
            self::assertSame($notifierFailure, $e->getPrevious());
        }

        self::assertSame(StatusEnum::Sending, $this->storedStatus($id));
        $critical = $this->logger->recordsAt(LogLevel::CRITICAL);
        self::assertCount(1, $critical);
        self::assertSame($id->toString(), $critical[0]['context']['invoice_id'] ?? null);
        self::assertSame($notifierFailure, $critical[0]['context']['exception'] ?? null);
        self::assertSame($databaseFailure, $critical[0]['context']['compensation_exception'] ?? null);
    }

    /** F12: the revert lost a race, and re-reading to verify the outcome failed too. */
    public function testFailedVerificationReadIsLoggedAsCriticalAndTheNotifierFailureIsReported(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $notifierFailure = new RuntimeException('Mail provider unavailable');
        $readFailure = new RuntimeException('Database unavailable');
        $this->notifier->whileNotifying(function () use ($id, $readFailure): void {
            $this->invoices->changeStatusConcurrently($id, StatusEnum::SentToClient);
            $this->invoices->beforeNextFind(static fn (): never => throw $readFailure);
        });
        $this->notifier->failWith($notifierFailure);

        try {
            $this->sendInvoice->handle($id);
            self::fail('Expected the send to fail.');
        } catch (InvoiceDeliveryFailed $e) {
            self::assertSame($notifierFailure, $e->getPrevious());
        }

        self::assertSame([], $this->logger->recordsAt(LogLevel::WARNING));
        $critical = $this->logger->recordsAt(LogLevel::CRITICAL);
        self::assertCount(1, $critical);
        self::assertSame($id->toString(), $critical[0]['context']['invoice_id'] ?? null);
        self::assertSame($notifierFailure, $critical[0]['context']['exception'] ?? null);
        self::assertSame($readFailure, $critical[0]['context']['read_exception'] ?? null);
    }

    /** ADR-4: "sending" is committed before notify(), so an early webhook is not lost. */
    public function testDeliveryConfirmedWhileNotifyingIsAccepted(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, self::line(1, 100));
        $confirmDelivery = new ConfirmInvoiceDelivery($this->invoices, $this->logger);
        $this->notifier->whileNotifying(
            static fn (Invoice $invoice) => $confirmDelivery->handle($invoice->id()),
        );

        $sent = $this->sendInvoice->handle($id);

        self::assertSame(StatusEnum::SentToClient, $sent->status());
        self::assertSame(StatusEnum::SentToClient, $this->storedStatus($id));
        self::assertSame([], $this->logger->recordsAt(LogLevel::WARNING));
    }

    /** F10. */
    public function testSendingUnknownInvoiceFails(): void
    {
        $this->expectException(InvoiceNotFound::class);

        $this->sendInvoice->handle(Uuid::uuid4());
    }

    private function storedInvoice(StatusEnum $status, ProductLine ...$lines): UuidInterface
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            $status,
            new Customer('Jane Doe', 'jane@example.com'),
            ...$lines,
        );
        $this->invoices->add($invoice);

        return $invoice->id();
    }

    private function storedStatus(UuidInterface $id): ?StatusEnum
    {
        return $this->invoices->find($id)?->status();
    }

    private static function line(int $quantity, int $unitPrice): ProductLine
    {
        return new ProductLine('Widget', $quantity, $unitPrice);
    }
}
