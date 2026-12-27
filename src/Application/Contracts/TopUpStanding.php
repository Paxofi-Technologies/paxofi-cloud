<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** An account's credit and the most it may add now, in minor units; `$room` is 0 when nothing more may be added, as while the credit is on hold (TF-11). */
final readonly class TopUpStanding
{
    public function __construct(public int $credit, public int $room, public bool $onHold = false)
    {
    }
}
