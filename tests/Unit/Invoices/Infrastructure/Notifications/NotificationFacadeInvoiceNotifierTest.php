<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Infrastructure\Notifications;

use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Modules\Invoices\Infrastructure\Notifications\NotificationFacadeInvoiceNotifier;
use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/** The adapter against the public Notifications API only (ADR-7); no Notifications internals. */
final class NotificationFacadeInvoiceNotifierTest extends TestCase
{
    public function testCustomerIsNotifiedWithTheInvoiceIdAsResourceId(): void
    {
        $invoice = Invoice::create(
            Uuid::uuid4(),
            new Customer('Jane Doe', 'jane@example.com'),
            new ProductLine('Widget', 1, 100),
        );
        /** @var list<NotifyData> $sent */
        $sent = [];
        $notifications = $this->createMock(NotificationFacadeInterface::class);
        $notifications->expects(self::once())
            ->method('notify')
            ->willReturnCallback(static function (NotifyData $data) use (&$sent): void {
                $sent[] = $data;
            });

        (new NotificationFacadeInvoiceNotifier($notifications))->notifyCustomer($invoice);

        self::assertCount(1, $sent);
        self::assertTrue($invoice->id()->equals($sent[0]->resourceId));
        self::assertSame('jane@example.com', $sent[0]->toEmail);
        self::assertNotSame('', trim($sent[0]->subject));
        self::assertNotSame('', trim($sent[0]->message));
    }
}
