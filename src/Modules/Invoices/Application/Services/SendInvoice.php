<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Services;

use Modules\Invoices\Application\Exceptions\ConcurrentInvoiceUpdate;
use Modules\Invoices\Application\Exceptions\InvoiceDeliveryFailed;
use Modules\Invoices\Application\Exceptions\InvoiceNotFound;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;
use Throwable;

final readonly class SendInvoice
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private InvoiceNotifierInterface $notifier,
        private LoggerInterface $logger,
    ) {}

    /**
     * 1. Domain check: only a sendable draft may be sent.
     * 2. Compare-and-set draft → sending, committed before the notifier is called (ADR-4), so a
     *    delivery confirmation that arrives while notify() is still running is accepted.
     * 3. Notify the customer, then re-read: the webhook may already have confirmed delivery.
     * 4. If the notifier fails, compensate (ADR-5); see compensate().
     *
     * @return Invoice the stored state after the send: "sending", or "sent-to-client" if delivery
     *                 was confirmed meanwhile (ADR-4, F6)
     *
     * @throws InvoiceNotFound
     * @throws InvalidStatusTransition when the invoice is not a draft
     * @throws InvoiceCannotBeSent when it has no product lines
     * @throws ConcurrentInvoiceUpdate when another request changed its status first
     * @throws InvoiceDeliveryFailed when the notifier failed and the invoice was not delivered
     */
    public function handle(UuidInterface $invoiceId): Invoice
    {
        $invoice = $this->invoices->find($invoiceId) ?? throw InvoiceNotFound::withId($invoiceId);

        $invoice->markAsSending();

        if (! $this->invoices->changeStatus($invoice, StatusEnum::Draft)) {
            throw ConcurrentInvoiceUpdate::forInvoice($invoiceId);
        }

        try {
            $this->notifier->notifyCustomer($invoice);
        } catch (Throwable $notifierFailure) {
            return $this->compensate($invoice, $notifierFailure);
        }

        // Invoices are never deleted; the fallback only keeps the return type honest.
        return $this->invoices->find($invoiceId) ?? $invoice;
    }

    /**
     * Moves the invoice back sending → draft with a compare-and-set and reports the failure.
     * Only this service moves an invoice from sending back to draft, so a lost compare-and-set
     * should mean the delivery webhook already marked it sent-to-client (F6): that is checked by
     * re-reading, and only then is the send reported as successful. Any other state reports the
     * original notifier failure. If the compensation itself fails, or the re-read that verifies a
     * lost revert fails, the persisted status is unknown: a critical log says it must be checked
     * before recovery, and the original notifier failure is reported (F12).
     *
     * @throws InvoiceDeliveryFailed
     */
    private function compensate(Invoice $invoice, Throwable $notifierFailure): Invoice
    {
        $context = [
            'invoice_id' => $invoice->id()->toString(),
            'exception' => $notifierFailure,
        ];

        try {
            $invoice->revertToDraft();
            $reverted = $this->invoices->changeStatus($invoice, StatusEnum::Sending);
        } catch (Throwable $compensationFailure) {
            $this->logger->critical(
                'Sending invoice failed and the revert to draft could not be confirmed; check the persisted status before recovery.',
                $context + ['compensation_exception' => $compensationFailure],
            );

            throw InvoiceDeliveryFailed::forInvoice($invoice->id(), $notifierFailure);
        }

        if ($reverted) {
            $this->logger->error('Sending invoice failed: the notifier threw; the invoice is back in draft.', $context);

            throw InvoiceDeliveryFailed::forInvoice($invoice->id(), $notifierFailure);
        }

        try {
            $current = $this->invoices->find($invoice->id());
        } catch (Throwable $readFailure) {
            $this->logger->critical(
                'Sending invoice failed, the revert to draft lost a race and the outcome could not be read; check the persisted status before recovery.',
                $context + ['read_exception' => $readFailure],
            );

            throw InvoiceDeliveryFailed::forInvoice($invoice->id(), $notifierFailure);
        }

        if ($current?->status() !== StatusEnum::SentToClient) {
            $this->logger->error(
                'Sending invoice failed and its status changed unexpectedly meanwhile; reporting the notifier failure.',
                $context + ['status' => $current?->status()->value],
            );

            throw InvoiceDeliveryFailed::forInvoice($invoice->id(), $notifierFailure);
        }

        $this->logger->warning('The notifier threw after delivery was confirmed; the invoice is reported as sent.', $context);

        return $current;
    }
}
