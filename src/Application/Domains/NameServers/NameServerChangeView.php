<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use PaxofiCloud\Domain\Provisioning\JobState;

/** One name server change as shown on a page (PV-173): never who asked. */
final readonly class NameServerChangeView
{
    /** @param list<string> $hosts */
    public function __construct(
        public string $id,
        public array $hosts,
        public JobState $state,
        public ?string $code,
        public \DateTimeImmutable $requestedAt,
    ) {
    }

    public function isOpen(): bool
    {
        return in_array($this->state, [JobState::Queued, JobState::Running, JobState::RetryWait], true);
    }

    /** @return array{nameservers: list<string>, state: string, code: ?string, requested_at: string} */
    public function toArray(): array
    {
        return [
            'nameservers' => $this->hosts,
            'state' => $this->state->value,
            'code' => $this->code,
            'requested_at' => $this->requestedAt->format(\DATE_ATOM),
        ];
    }
}
