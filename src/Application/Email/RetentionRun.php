<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

/** The result of one retention run (E-16): counts only. */
final readonly class RetentionRun
{
    public function __construct(
        public int $sent,
        public int $dead,
        public int $events,
        public bool $complete,
        public bool $failed,
    ) {
    }

    public function deleted(): int
    {
        return $this->sent + $this->dead;
    }
}
