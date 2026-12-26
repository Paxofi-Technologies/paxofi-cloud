<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Simulated;

use PaxofiCloud\Application\Contracts\HostingDomainProofReader;

/**
 * Staging only (THREAT-MODEL-HOSTING.md HO-6, HO-30): a domain starting with
 * simulate-verified shows the record without a real domain being needed.
 * Every other name is read from public DNS as in production.
 */
final readonly class SimulatedDomainProofs implements HostingDomainProofReader
{
    public const string VERIFIED = '_paxoficloud.simulate-verified';

    public function __construct(string $appEnv, private HostingDomainProofReader $real)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('Simulated domain proofs are never used in production.');
        }
    }

    public function shows(string $recordName, string $value): ?bool
    {
        return str_starts_with($recordName, self::VERIFIED) ? true : $this->real->shows($recordName, $value);
    }
}
