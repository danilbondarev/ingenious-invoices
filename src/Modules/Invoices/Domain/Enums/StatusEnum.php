<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Enums;

enum StatusEnum: string
{
    case Draft = 'draft';
    case Sending = 'sending';
    case SentToClient = 'sent-to-client';

    /**
     * Transitions from DESIGN.md §4. Sending → Draft exists only as compensation for a failed
     * notifier call. Repeating a status is never a transition; idempotency is the aggregate's job.
     */
    public function canTransitionTo(self $to): bool
    {
        return match ($this) {
            self::Draft => $to === self::Sending,
            self::Sending => $to === self::Draft || $to === self::SentToClient,
            self::SentToClient => false,
        };
    }
}
