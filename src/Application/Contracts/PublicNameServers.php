<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** Which name servers the internet sends a domain to (THREAT-MODEL-PROVISIONING.md PV-408). Provider worker only. */
interface PublicNameServers
{
    /** True when a public resolver finds one of ours, false when every one answers and none does, null when that is not known. */
    public function usesOurs(string $domain): ?bool;
}
