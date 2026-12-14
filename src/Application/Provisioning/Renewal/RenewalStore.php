<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

/** Renewal lines and confirmed renewals (PV-144, PV-146). */
interface RenewalStore
{
    public function line(string $orderId, int $lineNo): ?RenewalLine;

    /** Insert-only; a second record for the same line is ignored. */
    public function record(RenewedDomain $renewal): void;
}
