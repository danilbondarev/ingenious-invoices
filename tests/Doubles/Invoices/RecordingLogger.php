<?php

declare(strict_types=1);

namespace Tests\Doubles\Invoices;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $records = [];

    /** @param  array<mixed>  $context */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<array{message: string, context: array<mixed>}> */
    public function recordsAt(string $level): array
    {
        $records = [];

        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                $records[] = ['message' => $record['message'], 'context' => $record['context']];
            }
        }

        return $records;
    }
}
