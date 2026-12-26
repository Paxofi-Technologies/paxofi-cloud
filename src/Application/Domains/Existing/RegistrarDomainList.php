<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Every domain a registrar lists for our account (THREAT-MODEL-EXISTING-DOMAINS.md ED-4). Only a complete list becomes one of these. */
final readonly class RegistrarDomainList
{
    /**
     * @param list<RegistrarDomain> $domains
     * @param int $unreadable entries whose name we could not read
     */
    public function __construct(public array $domains, public int $unreadable = 0)
    {
    }
}
