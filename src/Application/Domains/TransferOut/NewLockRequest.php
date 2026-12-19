<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** A request about to be written (PV-275). No actor only for the worker's own lock (PV-280). */
final readonly class NewLockRequest
{
    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $kind,
        public ?string $actorId,
        public \DateTimeImmutable $now,
    ) {
        if (!in_array($kind, LockRequest::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown lock request kind.');
        }
        if ($actorId === null && $kind !== LockRequest::LOCK) {
            throw new \InvalidArgumentException('PV-280: only a lock is made without a person.');
        }
    }
}
