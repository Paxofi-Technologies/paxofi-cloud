<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/**
 * One domain of the account with what the contact page needs (PV-322, PV-327):
 * the contact we last sent (or the frozen invoice contact, when never
 * changed here) and the newest change. Only for the domain's own account.
 */
final readonly class DomainContactState
{
    public function __construct(
        public string $domainId,
        public string $name,
        public string $registrar,
        public bool $simulated,
        public ?DomainContact $contact,
        /** True when `contact` is the invoice contact of the registration, not one changed here. */
        public bool $fromInvoice,
        public ?ContactChangeView $change,
        public bool $onHold,
        /** ED-12: when staff linked the domain to this account. */
        public ?\DateTimeImmutable $staffLinkedAt = null,
    ) {
    }
}
