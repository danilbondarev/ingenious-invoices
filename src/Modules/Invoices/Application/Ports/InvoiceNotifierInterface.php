<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Ports;

use Modules\Invoices\Domain\Models\Invoice;

/**
 * What Invoices needs from "some notifier" (ADR-7). One Infrastructure adapter translates it to
 * the Notifications module; swapping that module touches this adapter, the inbound webhook
 * listener and the service provider that registers it.
 */
interface InvoiceNotifierInterface
{
    /**
     * Hands the invoice notification over for delivery. Delivery is confirmed later and
     * asynchronously, through ConfirmInvoiceDelivery.
     *
     * @throws \Throwable when the notification could not be handed over
     */
    public function notifyCustomer(Invoice $invoice): void;
}
