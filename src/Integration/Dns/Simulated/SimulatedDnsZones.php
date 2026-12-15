<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns\Simulated;

use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * The staging DNS provider (ADR-003 rule 10): accepts every change without
 * calling anything, for simulated domains only. A record whose name starts
 * with simulate-dns-refused is refused and one starting simulate-dns-timeout
 * fails as a timeout, so the failure paths can be tried end to end.
 */
final readonly class SimulatedDnsZones implements DnsZones
{
    public const string PROVIDER = 'simulated';
    public const string REFUSED = 'simulate-dns-refused';
    public const string TIMEOUT = 'simulate-dns-timeout';

    public function __construct(string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated DNS provider is never used in production.');
        }
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function simulated(): bool
    {
        return true;
    }

    public function createZone(string $zone): JobOutcome
    {
        return JobOutcome::succeeded();
    }

    public function replaceRecordSet(string $zone, string $name, RecordType $type, array $records): JobOutcome
    {
        if (str_starts_with($name, self::REFUSED)) {
            return JobOutcome::failed('dns_refused');
        }
        if (str_starts_with($name, self::TIMEOUT)) {
            return JobOutcome::retry('transport');
        }
        foreach ($records as $record) {
            if (!$record instanceof DnsRecord || $record->name !== $name || $record->type !== $type) {
                return JobOutcome::needsStaff('record_set_mismatch');
            }
        }

        return JobOutcome::succeeded();
    }

    public function deleteZone(string $zone): JobOutcome
    {
        return JobOutcome::succeeded();
    }
}
