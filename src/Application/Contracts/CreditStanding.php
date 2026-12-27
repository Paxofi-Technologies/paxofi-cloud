<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** An account's credit in minor units, and whether staff have put it on hold (THREAT-MODEL-PAYMENTS.md TF-11), when none of it can be spent. */
final readonly class CreditStanding
{
    public function __construct(public int $balance, public bool $onHold)
    {
    }

    public function spendable(): int
    {
        return $this->onHold ? 0 : $this->balance;
    }
}
