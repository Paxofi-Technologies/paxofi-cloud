<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** A domain the sweep looks at (PV-280, PV-281). */
final readonly class WatchedDomain
{
    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $name,
        public string $registrar,
        public bool $simulated,
        public ?\DateTimeImmutable $unlockedAt,
        public ?\DateTimeImmutable $transferStartedAt,
        public ?string $ownerEmail,
        public ?string $ownerName,
    ) {
    }

    public function key(): string
    {
        return DomainTransferOut::key($this->registrar, $this->simulated);
    }
}
