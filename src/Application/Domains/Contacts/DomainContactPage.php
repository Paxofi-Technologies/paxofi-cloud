<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** What My domains shows about one domain's contact (PV-322, PV-326 to PV-329). */
final readonly class DomainContactPage
{
    public function __construct(
        public DomainContactState $state,
        /** Null when a change is offered; else domain_suspended or contact_support. */
        public ?string $unavailable,
        /** PV-322: the member is the owner or an admin. */
        public bool $mayChange,
    ) {
    }

    /** @return array{domain_id: string, name: string, contact: ?array<string, ?string>, from_invoice: bool, change: ?array{state: string, code: ?string, requested_at: string}, changeable: bool, unchangeable_reason: ?string, may_change: bool} */
    public function toArray(): array
    {
        return [
            'domain_id' => $this->state->domainId,
            'name' => $this->state->name,
            'contact' => $this->state->contact?->toArray(),
            'from_invoice' => $this->state->fromInvoice,
            'change' => $this->state->change?->toArray(),
            'changeable' => $this->unavailable === null && !($this->state->change?->isOpen() ?? false),
            'unchangeable_reason' => $this->unavailable,
            'may_change' => $this->mayChange,
        ];
    }
}
