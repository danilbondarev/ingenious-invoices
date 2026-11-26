<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices;

use Tests\TestCase;

/** The README workflow end to end, through the real Notifications module and DummyDriver. */
final class InvoiceLifecycleTest extends TestCase
{
    public function testInvoiceIsCreatedSentAndConfirmedAsDelivered(): void
    {
        $id = $this->postJson('/api/invoices', [
            'customer' => ['name' => 'Jane Doe', 'email' => 'jane@example.com'],
            'product_lines' => [['name' => 'Widget', 'quantity' => 2, 'unit_price' => 1500]],
        ])->assertCreated()->json('data.id');
        self::assertIsString($id);

        $this->postJson("/api/invoices/{$id}/send")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'sending');

        $this->getJson("/api/notification/hook/delivered/{$id}")->assertNoContent();

        $this->getJson("/api/invoices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent-to-client')
            ->assertJsonPath('data.total_price', 3000);
    }
}
