<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

use PaxofiCloud\Domain\Orders\InvalidTransition;

/**
 * A provisioning job's state machine (THREAT-MODEL-PROVISIONING.md PV-5).
 * A transition not listed here throws.
 */
enum JobState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case RetryWait = 'retry_wait';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case NeedsStaff = 'needs_staff';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Queued, self::RetryWait => [self::Running],
            // A running job whose lease ran out goes back to retry_wait, or to needs_staff once its attempts are used (PV-7).
            self::Running => [self::Succeeded, self::RetryWait, self::Failed, self::NeedsStaff],
            // Only a staff action leaves needs_staff: queued again, or given up (PV-26).
            self::NeedsStaff => [self::Queued, self::Failed],
            self::Succeeded, self::Failed => [],
        };
    }

    /** @throws InvalidTransition */
    public function to(self $next): self
    {
        if (!in_array($next, $this->next(), true)) {
            throw new InvalidTransition('provisioning job', $this->value, $next->value);
        }

        return $next;
    }

    /** Still waiting for a result: the order is not finished while any job is open (PV-11). */
    public function isOpen(): bool
    {
        return !in_array($this, [self::Succeeded, self::Failed], true);
    }
}
