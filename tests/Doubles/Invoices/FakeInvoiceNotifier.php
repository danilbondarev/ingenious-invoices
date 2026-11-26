<?php

declare(strict_types=1);

namespace Tests\Doubles\Invoices;

use Closure;
use Modules\Invoices\Application\Ports\InvoiceNotifierInterface;
use Modules\Invoices\Domain\Models\Invoice;
use Throwable;

final class FakeInvoiceNotifier implements InvoiceNotifierInterface
{
    /** @var list<Invoice> */
    private array $notified = [];

    /** @var (Closure(Invoice): mixed)|null */
    private ?Closure $whileNotifying = null;

    private ?Throwable $failure = null;

    public function notifyCustomer(Invoice $invoice): void
    {
        $this->notified[] = $invoice;

        if ($this->whileNotifying !== null) {
            ($this->whileNotifying)($invoice);
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /** Every following notification is recorded, then fails with $failure. */
    public function failWith(Throwable $failure): void
    {
        $this->failure = $failure;
    }

    /**
     * Runs $action inside notifyCustomer(), before it returns or fails: for example a provider
     * calling the delivery webhook before notify() has returned.
     *
     * @param  Closure(Invoice): mixed  $action
     */
    public function whileNotifying(Closure $action): void
    {
        $this->whileNotifying = $action;
    }

    /** @return list<Invoice> */
    public function notifiedInvoices(): array
    {
        return $this->notified;
    }
}
