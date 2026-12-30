<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Reconciliation;

/** One company or server that is compared, such as Paystack or one hosting server. */
final readonly class Source
{
    public function __construct(public string $id, public Area $area, public string $label)
    {
        if (preg_match('/^[a-z0-9][a-z0-9:_-]{0,47}$/D', $id) !== 1) {
            throw new \InvalidArgumentException('A source id is a short code.');
        }
    }
}
