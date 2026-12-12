<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

/** One report source's messages over the alert window (E-17). */
final readonly class DeliveryCounts
{
    public function __construct(public int $sent, public int $hardBounced, public int $complained)
    {
        if ($sent < 0 || $hardBounced < 0 || $complained < 0) {
            throw new \InvalidArgumentException('Counts cannot be negative.');
        }
    }
}
