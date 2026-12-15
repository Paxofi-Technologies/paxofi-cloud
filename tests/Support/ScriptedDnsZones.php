<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A DNS provider that answers record set calls from a script and records what it was asked. Zone creation succeeds unless told otherwise. */
final class ScriptedDnsZones implements DnsZones
{
    /** @var list<string> */
    public array $zonesCreated = [];
    /** @var list<string> */
    public array $zonesDeleted = [];
    /** @var list<array{string, string, string, list<string>}> zone, name, type, provider content of each record */
    public array $calls = [];

    /** @param list<JobOutcome|\Throwable> $script */
    public function __construct(private bool $simulated, private array $script, private ?JobOutcome $createZone = null, private ?JobOutcome $deleteZone = null)
    {
    }

    public function provider(): string
    {
        return $this->simulated ? 'simulated' : 'scripted';
    }

    public function simulated(): bool
    {
        return $this->simulated;
    }

    public function createZone(string $zone): JobOutcome
    {
        $this->zonesCreated[] = $zone;

        return $this->createZone ?? JobOutcome::succeeded();
    }

    public function replaceRecordSet(string $zone, string $name, RecordType $type, array $records): JobOutcome
    {
        $this->calls[] = [$zone, $name, $type->value, array_map(static fn (DnsRecord $r): string => $r->providerContent(), $records)];
        $next = array_shift($this->script) ?? JobOutcome::retry('provider_error');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function deleteZone(string $zone): JobOutcome
    {
        $this->zonesDeleted[] = $zone;

        return $this->deleteZone ?? JobOutcome::succeeded();
    }
}
