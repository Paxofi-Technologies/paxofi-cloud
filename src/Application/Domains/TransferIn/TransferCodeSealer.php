<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferIn;

/**
 * Seals a transfer code in the web tier (PV-261): sealed to the provider
 * worker's key together with the domain, so the web tier can write it but
 * never read it back.
 */
interface TransferCodeSealer
{
    public function seal(string $domain, #[\SensitiveParameter] string $code): string;
}
