<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

/** What the registration handler reads and writes in our database (PV-17, PV-23). */
interface RegistrationStore
{
    public function line(string $orderId, int $lineNo): ?RegistrationLine;

    /** Records the domain once per order line; recording it again changes nothing (PV-23). */
    public function record(RegisteredDomain $domain): void;

    /** Whether any account holds a domain of this name with us, so its zone on our DNS servers is in use (DM-16). */
    public function nameHeld(string $name): bool;
}
