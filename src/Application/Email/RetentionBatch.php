<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

/** What one retention batch deleted: outbox rows and the delivery events that went with them. Counts only. */
final readonly class RetentionBatch
{
    public function __construct(public int $rows, public int $events)
    {
        if ($rows < 0 || $events < 0) {
            throw new \InvalidArgumentException('Retention counts cannot be negative.');
        }
    }
}
