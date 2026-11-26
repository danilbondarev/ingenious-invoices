<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Services;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;

final readonly class ConfirmInvoiceDelivery
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private LoggerInterface $logger,
    ) {}

    /**
     * Moves a sending invoice to sent-to-client. Expected situations never throw (ADR-6): the
     * webhook is shared by every module, providers repeat deliveries, and a confirmation can
     * arrive for an invoice whose failed send was reverted to draft.
     */
    public function handle(UuidInterface $invoiceId): void
    {
        $invoice = $this->invoices->find($invoiceId);

        if ($invoice === null) {
            $this->logger->debug('Delivery confirmation ignored: no such invoice, the id may belong to another module.', [
                'invoice_id' => $invoiceId->toString(),
            ]);

            return;
        }

        if ($invoice->status() === StatusEnum::SentToClient) {
            return;
        }

        try {
            $invoice->markAsSentToClient();
        } catch (InvalidStatusTransition $e) {
            $this->logger->warning('Delivery confirmation ignored: the invoice is not being sent.', [
                'invoice_id' => $invoiceId->toString(),
                'status' => $e->from->value,
            ]);

            return;
        }

        if (! $this->invoices->changeStatus($invoice, StatusEnum::Sending)) {
            $this->logger->warning('Delivery confirmation not applied: the invoice status changed concurrently.', [
                'invoice_id' => $invoiceId->toString(),
            ]);
        }
    }
}
