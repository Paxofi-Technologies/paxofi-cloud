<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Audit;

/** The result of one audit context purge (T-51): counts only. */
final readonly class ContextPurgeRun
{
    public function __construct(
        public int $rows,
        public int $batches,
        public bool $complete,
        public bool $failed,
    ) {
    }
}
