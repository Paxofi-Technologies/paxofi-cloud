<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Identity\CustomerTally;

/** Customer counts for the staff Overview (identity §6.38). One aggregate read; no rows. */
interface CustomerCountSource
{
    /** @param \DateTimeImmutable $newSince sign-ups from this moment on count as new */
    public function tally(\DateTimeImmutable $newSince): CustomerTally;
}
