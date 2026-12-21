<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** A customer's checked request about to be written (PV-325, PV-327). */
final readonly class NewContactChange
{
    /** @param list<string> $available "registrar:simulated|real" keys with a confirmed call (PV-328) */
    public function __construct(
        public string $domainId,
        public string $accountId,
        public DomainContact $contact,
        public string $actorId,
        public \DateTimeImmutable $now,
        public array $available,
    ) {
    }
}
