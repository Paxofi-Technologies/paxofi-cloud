<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** What the store knows about one domain's lock and transfer out (PV-276, PV-281). */
final readonly class DomainLockState
{
    public const string LOCKED = 'locked';
    public const string UNLOCKED = 'unlocked';
    public const string UNKNOWN = 'unknown';

    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $name,
        public string $registrar,
        public bool $simulated,
        /** locked, unlocked or unknown: the latest succeeded lock or unlock request. */
        public string $lock,
        public ?\DateTimeImmutable $lockChangedAt,
        /** The kind of the open lock or unlock request, if any. */
        public ?string $openLockKind,
        public bool $codeOpen,
        /** Code requests made in the last 24 hours. */
        public int $codeRequestsToday,
        public ?\DateTimeImmutable $transferStartedAt,
    ) {
    }
}
