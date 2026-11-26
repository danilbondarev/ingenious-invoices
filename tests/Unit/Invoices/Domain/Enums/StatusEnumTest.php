<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain\Enums;

use Modules\Invoices\Domain\Enums\StatusEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatusEnumTest extends TestCase
{
    #[DataProvider('everyPairOfStatuses')]
    public function testStateMachineAllowsOnlyDocumentedTransitions(
        StatusEnum $from,
        StatusEnum $to,
        bool $allowed,
    ): void {
        self::assertSame($allowed, $from->canTransitionTo($to));
    }

    /**
     * The full matrix from DESIGN.md §4. "sent-to-client → sent-to-client" is an idempotent
     * no-op handled by the aggregate, not a transition.
     *
     * @return iterable<string, array{StatusEnum, StatusEnum, bool}>
     */
    public static function everyPairOfStatuses(): iterable
    {
        yield 'draft → draft' => [StatusEnum::Draft, StatusEnum::Draft, false];
        yield 'draft → sending' => [StatusEnum::Draft, StatusEnum::Sending, true];
        yield 'draft → sent-to-client' => [StatusEnum::Draft, StatusEnum::SentToClient, false];
        yield 'sending → draft (compensation)' => [StatusEnum::Sending, StatusEnum::Draft, true];
        yield 'sending → sending' => [StatusEnum::Sending, StatusEnum::Sending, false];
        yield 'sending → sent-to-client' => [StatusEnum::Sending, StatusEnum::SentToClient, true];
        yield 'sent-to-client → draft' => [StatusEnum::SentToClient, StatusEnum::Draft, false];
        yield 'sent-to-client → sending' => [StatusEnum::SentToClient, StatusEnum::Sending, false];
        yield 'sent-to-client → sent-to-client' => [StatusEnum::SentToClient, StatusEnum::SentToClient, false];
    }
}
