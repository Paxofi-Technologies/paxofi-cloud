<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/** One Check now answer (SS-7). The reason is a fixed code, never an error message. */
final readonly class ReachResult
{
    public const array REASONS = ['dns', 'non_public', 'connect', 'tls', 'not_set_up'];

    public function __construct(
        public bool $reachable,
        public ?string $reason,
        public int $milliseconds,
    ) {
        if ($reason !== null && !in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown reachability reason.');
        }
    }
}
