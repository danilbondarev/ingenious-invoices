<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure\Listeners;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Tests\Doubles\Invoices\RecordingLogger;
use Tests\TestCase;

/**
 * Through the real Notifications webhook: GET /api/notification/hook/delivered/{uuid} always
 * answers 204 for a well-formed UUID, so the listener must never throw for these cases (ADR-6).
 */
final class DeliveryWebhookTest extends TestCase
{
    /** F7. */
    public function testRepeatedDeliveryWebhookKeepsInvoiceSentToClient(): void
    {
        $id = $this->storedInvoice(StatusEnum::Sending);

        $this->deliveredWebhook($id)->assertNoContent();
        $this->deliveredWebhook($id)->assertNoContent();

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent-to-client']);
    }

    /** F8: the webhook is shared by every module, so the id may not be an invoice. */
    public function testDeliveryWebhookForUnknownIdChangesNothing(): void
    {
        $logger = $this->recordingLogger();
        $otherInvoice = $this->storedInvoice(StatusEnum::Sending);

        $this->deliveredWebhook(Uuid::uuid4()->toString())->assertNoContent();

        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseHas('invoices', ['id' => $otherInvoice, 'status' => 'sending']);
        self::assertCount(1, $logger->recordsAt(LogLevel::DEBUG));
    }

    /** F9. */
    public function testDeliveryWebhookForDraftInvoiceIsIgnoredWithAWarning(): void
    {
        $logger = $this->recordingLogger();
        $id = $this->storedInvoice(StatusEnum::Draft);

        $this->deliveredWebhook($id)->assertNoContent();

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft']);
        $warnings = $logger->recordsAt(LogLevel::WARNING);
        self::assertCount(1, $warnings);
        self::assertSame($id, $warnings[0]['context']['invoice_id'] ?? null);
    }

    /**
     * F11: the webhook is the first thing a fresh application handles, so nothing has resolved an
     * Invoices service yet; a deferred provider would never boot and the event would have no
     * listener. The application is booted through the HTTP kernel, as public/index.php does:
     * refreshApplication() boots through the console kernel, which loads every deferred
     * provider and would hide exactly this bug.
     */
    public function testDeliveryWebhookIsHandledInAFreshApplication(): void
    {
        $id = Uuid::uuid4()->toString();
        DB::table('invoices')->insert([
            'id' => $id,
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'status' => StatusEnum::Sending->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var Application $app */
        $app = require $this->app->basePath('bootstrap/app.php');
        $kernel = $app->make(HttpKernel::class);
        $kernel->bootstrap();
        $this->app = $app;
        $this->restoreInMemoryDatabase();

        $request = Request::create(
            "/api/notification/hook/delivered/{$id}",
            'GET',
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent-to-client']);
    }

    /** @return TestResponse<Response> */
    private function deliveredWebhook(string $id): TestResponse
    {
        return $this->getJson("/api/notification/hook/delivered/{$id}");
    }

    private function storedInvoice(StatusEnum $status): string
    {
        $invoice = Invoice::reconstitute(
            Uuid::uuid4(),
            $status,
            new Customer('Jane Doe', 'jane@example.com'),
            new ProductLine('Widget', 1, 100),
        );
        $this->app->make(InvoiceRepositoryInterface::class)->add($invoice);

        return $invoice->id()->toString();
    }

    /** Replaces only the LoggerInterface binding, so nothing is written to storage/logs. */
    private function recordingLogger(): RecordingLogger
    {
        $logger = new RecordingLogger;
        $this->app->instance(LoggerInterface::class, $logger);

        return $logger;
    }
}
