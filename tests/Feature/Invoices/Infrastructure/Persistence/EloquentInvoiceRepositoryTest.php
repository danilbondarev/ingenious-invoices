<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure\Persistence;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Infrastructure\Persistence\EloquentInvoiceRepository;
use Ramsey\Uuid\UuidInterface;

final class EloquentInvoiceRepositoryTest extends InvoiceRepositoryContractTestCase
{
    protected function createRepository(): InvoiceRepositoryInterface
    {
        return $this->app->make(EloquentInvoiceRepository::class);
    }

    protected function changeStatusConcurrently(UuidInterface $id, StatusEnum $status): void
    {
        DB::table('invoices')->where('id', $id->toString())->update(['status' => $status->value]);
    }

    public function testInvoiceIsNotStoredWhenItsProductLinesCannotBe(): void
    {
        DB::statement(<<<'SQL'
            CREATE TRIGGER reject_product_lines BEFORE INSERT ON invoice_product_lines
            BEGIN SELECT RAISE(ABORT, 'product line rejected'); END
            SQL);
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 1, 100));

        try {
            $this->repository->add($invoice);
            self::fail('Expected the product line insert to fail.');
        } catch (QueryException) {
        }

        self::assertNull($this->repository->find($invoice->id()));
        self::assertSame(0, DB::table('invoices')->count());
    }

    /**
     * ADR-3: compare and swap are one statement, with no read before the write. Only that and
     * the two predicates are asserted; the rest of the SQL is the query builder's business.
     */
    public function testStatusChangeIsOneStatementConditionalOnIdAndExpectedStatus(): void
    {
        $invoice = self::invoice(StatusEnum::Draft, self::line('Widget', 1, 100));
        $this->repository->add($invoice);
        $invoice->markAsSending();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $saved = $this->repository->changeStatus($invoice, StatusEnum::Draft);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        self::assertTrue($saved);
        self::assertCount(1, $queries);
        // Identifier quoting is optional, so the predicates match on any grammar.
        self::assertMatchesRegularExpression('/\bwhere\b.*\bid["`\]]?\s*=\s*\?/i', $queries[0]['query']);
        self::assertMatchesRegularExpression('/\bwhere\b.*\bstatus["`\]]?\s*=\s*\?/i', $queries[0]['query']);
        self::assertContains($invoice->id()->toString(), $queries[0]['bindings']);
        self::assertContains(StatusEnum::Draft->value, $queries[0]['bindings']);
    }
}
