<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** Where a provider's breaker stands (THREAT-MODEL-PROVISIONING.md PV-375), worst last. */
enum CircuitState: int
{
    case Closed = 0;
    /** The pause is over; one call at a time may try the provider (PV-53). */
    case HalfOpen = 1;
    case Open = 2;

    public function worse(self $other): self
    {
        return $this->value >= $other->value ? $this : $other;
    }

    public function better(self $other): self
    {
        return $this->value <= $other->value ? $this : $other;
    }
}
