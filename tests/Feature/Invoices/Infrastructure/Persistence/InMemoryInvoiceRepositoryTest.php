<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure\Persistence;

use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Ramsey\Uuid\UuidInterface;
use Tests\Doubles\Invoices\InMemoryInvoiceRepository;

/** Pins the double used by the Application tests to the same contract as the database. */
final class InMemoryInvoiceRepositoryTest extends InvoiceRepositoryContractTestCase
{
    private InMemoryInvoiceRepository $inMemory;

    protected function createRepository(): InvoiceRepositoryInterface
    {
        return $this->inMemory = new InMemoryInvoiceRepository;
    }

    protected function changeStatusConcurrently(UuidInterface $id, StatusEnum $status): void
    {
        $this->inMemory->changeStatusConcurrently($id, $status);
    }
}
