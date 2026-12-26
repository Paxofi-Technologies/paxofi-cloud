<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** One WHM server of the pool with its limits and last good reading (THREAT-MODEL-HOSTING.md HO-2, HO-3). */
final readonly class HostingServer
{
    /** A reading older than this says nothing about room for a new account (HO-3). */
    public const int FRESH_SECONDS = 1800;

    public function __construct(
        public string $id,
        public string $name,
        public string $hostName,
        public ServerState $state,
        public int $maxAccounts,
        public int $maxDiskPercent,
        public ?ServerReading $reading = null,
        public ?\DateTimeImmutable $readAt = null,
        public ?\DateTimeImmutable $triedAt = null,
        public ?string $lastCode = null,
    ) {
    }

    public function hasFreshReading(\DateTimeImmutable $at): bool
    {
        return $this->reading !== null && $this->readAt !== null
            && $at->getTimestamp() - $this->readAt->getTimestamp() < self::FRESH_SECONDS;
    }

    public function offers(string $package): bool
    {
        return $this->reading !== null && in_array($package, $this->reading->packages, true);
    }

    /** HO-3: open, read recently, and under both limits. */
    public function hasRoom(\DateTimeImmutable $at): bool
    {
        return $this->state === ServerState::Open
            && $this->hasFreshReading($at)
            && $this->reading !== null
            && $this->reading->accounts < $this->maxAccounts
            && $this->reading->diskPercent < $this->maxDiskPercent;
    }
}
