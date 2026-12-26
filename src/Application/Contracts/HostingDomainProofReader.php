<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** Reads a customer's TXT record from public DNS (THREAT-MODEL-HOSTING.md HO-8). Provider worker only. */
interface HostingDomainProofReader
{
    /** True when every resolver shows the value, false when one shows it is not there, null when that is not known. */
    public function shows(string $recordName, string $value): ?bool;
}
