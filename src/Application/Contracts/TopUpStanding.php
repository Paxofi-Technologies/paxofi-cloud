<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** The credit an account can spend and the most it may add now, in minor units; `$room` is 0 when nothing more may be added. */
final readonly class TopUpStanding
{
    public function __construct(public int $credit, public int $room)
    {
    }
}
