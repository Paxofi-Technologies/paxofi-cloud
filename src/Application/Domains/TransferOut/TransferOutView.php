<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** What My domains shows about a domain's lock and transfer out (PV-276, PV-285). Never the code. */
final readonly class TransferOutView
{
    public function __construct(
        public DomainLockState $state,
        public bool $available,
        public ?\DateTimeImmutable $relockAt,
        public int $codeEmailsLeft,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $s = $this->state;

        return [
            'domain_id' => $s->domainId,
            'domain' => $s->name,
            'available' => $this->available,
            'lock' => $s->lock,
            'lock_changed_at' => $s->lockChangedAt?->format(\DATE_ATOM),
            'pending_lock' => $s->openLockKind,
            'code_pending' => $s->codeOpen,
            'code_emails_left' => $this->codeEmailsLeft,
            'relock_at' => $this->relockAt?->format(\DATE_ATOM),
            'transfer_out' => $s->transferStartedAt === null ? 'none' : 'pending',
            'transfer_started_at' => $s->transferStartedAt?->format(\DATE_ATOM),
        ];
    }
}
