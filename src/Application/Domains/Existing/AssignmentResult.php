<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** What the store did with a proposal, checked under the entry's lock. `result` is DONE or an ExistingDomainRefused code. */
final readonly class AssignmentResult
{
    public const string DONE = 'done';

    /** @param self::DONE|ExistingDomainRefused::* $result */
    public function __construct(
        public string $result,
        public ?string $proposalId = null,
        public ?string $kind = null,
        public ?string $accountId = null,
        public ?string $domainId = null,
        public ?string $domainName = null,
        public ?string $ownerEmail = null,
        public ?string $ownerName = null,
    ) {
    }

    /** @param ExistingDomainRefused::* $reason */
    public function refused(string $reason): self
    {
        return new self($reason, $this->proposalId, $this->kind, $this->accountId, $this->domainId, $this->domainName);
    }
}
