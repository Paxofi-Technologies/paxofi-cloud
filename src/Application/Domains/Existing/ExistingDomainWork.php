<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** A small piece of the provider worker's work on existing domains that goes before the daily lists. */
interface ExistingDomainWork
{
    /** @return int 0 when there was nothing to do */
    public function runOnce(): int;
}
