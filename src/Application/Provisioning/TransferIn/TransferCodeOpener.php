<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

/**
 * Opens a sealed transfer code in the provider worker (PV-261). Only the
 * provider worker holds the key that can.
 */
interface TransferCodeOpener
{
    /** The code, or null when it cannot be opened or was sealed for another domain. */
    public function open(string $sealed, string $domain): ?string;
}
