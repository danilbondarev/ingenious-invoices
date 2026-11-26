<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Notifications;

use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;

/**
 * Anti-corruption layer (ADR-7): the only outbound integration point with Notifications. The invoice id
 * is the resource id, which the delivery webhook later hands back to ConfirmInvoiceDelivery.
 */
final readonly class NotificationFacadeInvoiceNotifier implements InvoiceNotifierInterface
{
    public function __construct(
        private NotificationFacadeInterface $notifications,
    ) {}

    public function notifyCustomer(Invoice $invoice): void
    {
        $this->notifications->notify(new NotifyData(
            resourceId: $invoice->id(),
            toEmail: $invoice->customer()->email,
            subject: sprintf('Your invoice %s', $invoice->id()->toString()),
            message: sprintf(
                'Hello %s, your invoice %s has been issued.',
                $invoice->customer()->name,
                $invoice->id()->toString(),
            ),
        ));
    }
}
