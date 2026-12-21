<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** A change the worker holds under a lease (PV-325). The contact is read from its own table. */
final readonly class ClaimedContactChange
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        public string $orderId,
        public string $domain,
        public string $registrar,
        public bool $simulated,
        public DomainContact $contact,
        public int $attempt,
        public string $leaseToken,
    ) {
    }
}
