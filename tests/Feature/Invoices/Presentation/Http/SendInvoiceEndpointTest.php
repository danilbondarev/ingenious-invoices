<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Presentation\Http;

use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Application\Services\ConfirmInvoiceDelivery;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tests\Doubles\Invoices\FakeInvoiceNotifier;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;
use Tests\Doubles\Invoices\RecordingLogger;
use Tests\TestCase;

/** POST /api/invoices/{id}/send (DESIGN.md §6). */
final class SendInvoiceEndpointTest extends TestCase
{
    public function testDraftInvoiceIsAcceptedForSending(): void
    {
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 2, 1500));

        $this->postJson("/api/invoices/{$id}/send")
            ->assertAccepted()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'sending');

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sending']);
    }

    /** F1. */
    public function testInvoiceWithoutLinesCannotBeSent(): void
    {
        $notifier = $this->fakeNotifier();
        $id = $this->storedInvoice(StatusEnum::Draft);

        $this->postJson("/api/invoices/{$id}/send")
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        self::assertSame([], $notifier->notifiedInvoices());
    }

    /** F3. */
    public function testInvoiceThatIsNoLongerADraftCannotBeSentAgain(): void
    {
        $notifier = $this->fakeNotifier();
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 1, 100));
        $this->postJson("/api/invoices/{$id}/send")->assertAccepted();

        $this->postJson("/api/invoices/{$id}/send")
            ->assertConflict()
            ->assertExactJson(['message' => 'Invoice is not a draft (status: sending)']);

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sending']);
        self::assertCount(1, $notifier->notifiedInvoices());
    }

    /** F4: another request committed between this one's read and its compare-and-set. */
    public function testSendThatLosesTheRaceIsAConflict(): void
    {
        $notifier = $this->fakeNotifier();
        $invoices = new InMemoryInvoiceRepository;
        $this->app->instance(InvoiceRepositoryInterface::class, $invoices);
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 1, 100));
        $invoices->beforeNextStatusChange(
            static fn () => $invoices->changeStatusConcurrently(Uuid::fromString($id), StatusEnum::Sending),
        );

        $this->postJson("/api/invoices/{$id}/send")
            ->assertConflict()
            ->assertJsonStructure(['message']);

        self::assertSame([], $notifier->notifiedInvoices());
    }

    /** F5. */
    public function testNotifierFailureIsABadGatewayAndTheInvoiceStaysADraft(): void
    {
        $logger = $this->recordingLogger();
        $this->fakeNotifier()->failWith(new RuntimeException('Mail provider unavailable'));
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 1, 100));

        $this->postJson("/api/invoices/{$id}/send")
            ->assertStatus(502)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        self::assertCount(1, $logger->recordsAt(LogLevel::ERROR));
    }

    /** F6: the API must not report failure for a delivered invoice. */
    public function testInvoiceDeliveredBeforeTheNotifierFailsIsReportedAsSent(): void
    {
        $this->recordingLogger();
        $notifier = $this->fakeNotifier();
        $notifier->whileNotifying(
            fn (Invoice $invoice) => $this->app->make(ConfirmInvoiceDelivery::class)->handle($invoice->id()),
        );
        $notifier->failWith(new RuntimeException('Provider timed out after delivering'));
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 1, 100));

        $this->postJson("/api/invoices/{$id}/send")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent-to-client');

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent-to-client']);
    }

    /** ADR-4: the webhook arrived while notify() was running; the send is already complete. */
    public function testInvoiceConfirmedWhileSendingIsReportedAsSent(): void
    {
        $notifier = $this->fakeNotifier();
        $notifier->whileNotifying(
            fn (Invoice $invoice) => $this->app->make(ConfirmInvoiceDelivery::class)->handle($invoice->id()),
        );
        $id = $this->storedInvoice(StatusEnum::Draft, new ProductLine('Widget', 1, 100));

        $this->postJson("/api/invoices/{$id}/send")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent-to-client');

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent-to-client']);
    }

    /** F10. */
    public function testUnknownInvoiceCannotBeSent(): void
    {
        $this->postJson('/api/invoices/'.Uuid::uuid4()->toString().'/send')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function testMalformedInvoiceIdCannotBeSent(): void
    {
        $this->postJson('/api/invoices/not-a-uuid/send')->assertNotFound();
    }

    private function storedInvoice(StatusEnum $status, ProductLine ...$lines): string
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            $status,
            new Customer('Jane Doe', 'jane@example.com'),
            ...$lines,
        );
        $this->app->make(InvoiceRepositoryInterface::class)->add($invoice);

        return $invoice->id()->toString();
    }

    private function fakeNotifier(): FakeInvoiceNotifier
    {
        $notifier = new FakeInvoiceNotifier;
        $this->app->instance(InvoiceNotifierInterface::class, $notifier);

        return $notifier;
    }

    /** Replaces only the LoggerInterface binding, so nothing is written to storage/logs. */
    private function recordingLogger(): RecordingLogger
    {
        $logger = new RecordingLogger;
        $this->app->instance(LoggerInterface::class, $logger);

        return $logger;
    }
}
