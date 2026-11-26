<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure\Persistence;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Models\Invoice;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Tests\TestCase;

/**
 * One contract, two implementations: the Eloquent repository used in production and the
 * in-memory double used by the Application tests. Running the same cases against both proves
 * that the double has the database's compare-and-set semantics (ADR-3).
 */
abstract class InvoiceRepositoryContractTestCase extends TestCase
{
    protected InvoiceRepositoryInterface $repository;

    abstract protected function createRepository(): InvoiceRepositoryInterface;

    /** Simulates another process committing a status change between our read and our write. */
    abstract protected function changeStatusConcurrently(UuidInterface $id, StatusEnum $status): void;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = $this->createRepository();
    }

    public function testAddedInvoiceIsFoundWithItsCustomerLinesAndStatus(): void
    {
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 2, 1500), self::line('Gadget', 1, 999));

        $this->repository->add($invoice);
        $found = $this->repository->find($invoice->id());

        self::assertNotNull($found);
        self::assertTrue($invoice->id()->equals($found->id()));
        self::assertSame(StatusEnum::Draft, $found->status());
        self::assertEquals($invoice->customer(), $found->customer());
        self::assertEquals($invoice->productLines(), $found->productLines());
        self::assertSame(3999, $found->totalPrice());
    }

    public function testInvoiceWithoutProductLinesIsStored(): void
    {
        $invoice = self::invoice(StatusEnum::Draft);

        $this->repository->add($invoice);

        self::assertSame([], $this->repository->find($invoice->id())?->productLines());
    }

    public function testProductLinesComeBackInTheOrderTheyWereAdded(): void
    {
        $lines = array_map(
            static fn (string $name): ProductLine => self::line($name, 1, 100),
            ['Zeta', 'Alpha', 'Mu', 'Beta', 'Omega'],
        );
        $invoice = self::invoice(StatusEnum::Draft, ...$lines);

        $this->repository->add($invoice);

        self::assertEquals($lines, $this->repository->find($invoice->id())?->productLines());
    }

    public function testFindingUnknownInvoiceReturnsNothing(): void
    {
        self::assertNull($this->repository->find(Uuid::uuid4()));
    }

    public function testChangesToAnInvoiceAreNotStoredUntilItsStatusIsSaved(): void
    {
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 1, 100));
        $this->repository->add($invoice);

        $invoice->markAsSending();
        $this->repository->find($invoice->id())?->markAsSending();

        self::assertSame(StatusEnum::Draft, $this->repository->find($invoice->id())?->status());
    }

    public function testStatusChangeIsSavedWhenStoredStatusIsTheExpectedOne(): void
    {
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 1, 100));
        $this->repository->add($invoice);
        $loaded = $this->repository->find($invoice->id());
        self::assertNotNull($loaded);

        $loaded->markAsSending();

        self::assertTrue($this->repository->changeStatus($loaded, StatusEnum::Draft));
        self::assertSame(StatusEnum::Sending, $this->repository->find($invoice->id())?->status());
    }

    public function testStatusChangeLosesTheRaceWhenStatusChangedBehindItsBack(): void
    {
        $invoice = self::invoice(StatusEnum::Sending, self::line('Widget', 1, 100));
        $this->repository->add($invoice);
        $loaded = $this->repository->find($invoice->id());
        self::assertNotNull($loaded);

        $this->changeStatusConcurrently($invoice->id(), StatusEnum::SentToClient);
        $loaded->revertToDraft();

        self::assertFalse($this->repository->changeStatus($loaded, StatusEnum::Sending));
        self::assertSame(StatusEnum::SentToClient, $this->repository->find($invoice->id())?->status());
    }

    public function testOnlyTheFirstOfTwoStatusChangesFromTheSameReadWins(): void
    {
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 1, 100));
        $this->repository->add($invoice);
        $first = $this->repository->find($invoice->id());
        $second = $this->repository->find($invoice->id());
        self::assertNotNull($first);
        self::assertNotNull($second);

        $first->markAsSending();
        $second->markAsSending();

        self::assertTrue($this->repository->changeStatus($first, StatusEnum::Draft));
        self::assertFalse($this->repository->changeStatus($second, StatusEnum::Draft));
        self::assertSame(StatusEnum::Sending, $this->repository->find($invoice->id())?->status());
    }

    public function testStatusChangeOfUnknownInvoiceIsRejected(): void
    {
        $invoice = self::invoice(StatusEnum::Sending, self::line('Widget', 1, 100));

        self::assertFalse($this->repository->changeStatus($invoice, StatusEnum::Draft));
        self::assertNull($this->repository->find($invoice->id()));
    }

    protected static function invoice(StatusEnum $status, ProductLine ...$lines): Invoice
    {
        return Invoice::reconstitute(Uuid::uuid4(), $status, new Customer('Jane Doe', 'jane@example.com'), ...$lines);
    }

    protected static function line(string $name, int $quantity, int $unitPrice): ProductLine
    {
        return new ProductLine($name, $quantity, $unitPrice);
    }
}
