<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/**
 * What one of our name servers said about the test zone
 * (THREAT-MODEL-SERVICE-STATUS.md SS-15). A null time means it answered, but
 * with an error or without a readable value.
 */
final readonly class NameServerAnswer
{
    /**
     * @param ?int $canaryAt when the hidden primary last wrote the test zone, Unix seconds
     * @param ?int $backupAt when the last good DNS backup was made, 0 for none yet
     */
    public function __construct(
        public ?int $canaryAt,
        public ?int $backupAt,
        public int $milliseconds,
    ) {
    }
}
