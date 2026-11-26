<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Listeners;

use Modules\Invoices\Application\Services\ConfirmInvoiceDelivery;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * Translates the Notifications event into the Invoices use case; the decisions live in
 * ConfirmInvoiceDelivery. Synchronous on purpose (no ShouldQueue): docker-compose.yml runs no
 * queue worker, so a queued listener would never run (DESIGN.md §2).
 */
final readonly class WebhookDeliveredListener
{
    public function __construct(
        private ConfirmInvoiceDelivery $confirmInvoiceDelivery,
    ) {}

    public function handle(WebhookDeliveredEvent $event): void
    {
        $this->confirmInvoiceDelivery->handle($event->resourceId);
    }
}
