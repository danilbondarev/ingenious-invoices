<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Infrastructure\Listeners\WebhookDeliveredListener;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use Modules\Invoices\Infrastructure\Persistence\EloquentInvoiceRepository;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;

/**
 * Deliberately NOT a DeferrableProvider: a deferred provider boots only when one of its
 * bindings is resolved, and a webhook request resolves none of them, so the listener below
 * would never be registered (DESIGN.md §3 Wiring; guarded by F11).
 */
final class InvoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepositoryInterface::class, EloquentInvoiceRepository::class);
        $this->app->bind(InvoiceNotifierInterface::class, NotificationFacadeInvoiceNotifier::class);
    }

    public function boot(): void
    {
        // Explicit: Laravel's event discovery only scans app/Listeners.
        Event::listen(WebhookDeliveredEvent::class, WebhookDeliveredListener::class);
    }
}
