<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** A change the worker holds under a lease (PV-325). The contact is read from its own table; null when it does not open (PV-391). */
final readonly class ClaimedContactChange
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        /** The order, or the domain itself when it has none (ED-16): what a staff alert names. */
        public string $orderId,
        public string $domain,
        public string $registrar,
        public bool $simulated,
        public ?DomainContact $contact,
        public int $attempt,
        public string $leaseToken,
    ) {
    }
}
