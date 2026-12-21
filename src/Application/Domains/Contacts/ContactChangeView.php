<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Domain\Provisioning\JobState;

/** The newest contact change of a domain as shown on a page: its state only, never who asked. */
final readonly class ContactChangeView
{
    public function __construct(
        public string $id,
        public JobState $state,
        public ?string $code,
        public \DateTimeImmutable $requestedAt,
    ) {
    }

    public function isOpen(): bool
    {
        return in_array($this->state, [JobState::Queued, JobState::Running, JobState::RetryWait], true);
    }

    /** @return array{state: string, code: ?string, requested_at: string} */
    public function toArray(): array
    {
        return ['state' => $this->state->value, 'code' => $this->code, 'requested_at' => $this->requestedAt->format(\DATE_ATOM)];
    }
}
