<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Provisioning\JobState;

/** One DNS change as staff see it (PV-361): never who made it, and never a record's value. */
final readonly class StaffDnsChange
{
    /** @param bool $superseded a newer change covers the same name and type, so this one no longer matters */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public JobState $state,
        public ?string $code,
        public \DateTimeImmutable $requestedAt,
        public bool $superseded,
    ) {
    }

    /** Still stuck: it needs staff and nothing newer replaced it. */
    public function stuck(): bool
    {
        return $this->state === JobState::NeedsStaff && !$this->superseded;
    }

    /** @return array{id: string, name: string, type: string, state: string, code: ?string, requested_at: string, superseded: bool, resendable: bool} */
    public function toArray(bool $zoneOpen): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'state' => $this->state->value,
            'code' => $this->code,
            'requested_at' => $this->requestedAt->format(\DATE_ATOM),
            'superseded' => $this->superseded,
            'resendable' => $zoneOpen && $this->stuck(),
        ];
    }
}
