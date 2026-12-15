<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Dns\Simulated\SimulatedDnsZones;
use PHPUnit\Framework\TestCase;

/** Staging's DNS provider (ADR-003): never in production, and record names that ask for a refusal or a timeout get one. */
final class SimulatedDnsZonesTest extends TestCase
{
    public function testItIsNeverBuiltForProduction(): void
    {
        $this->expectException(\LogicException::class);
        new SimulatedDnsZones('production');
    }

    public function testRecordNamesChooseTheOutcome(): void
    {
        $dns = new SimulatedDnsZones('staging');
        $record = static fn (string $name): DnsRecord => DnsRecord::parse(['name' => $name, 'type' => 'A', 'value' => '192.0.2.1'], 'example.com');

        self::assertTrue($dns->simulated());
        self::assertSame(JobOutcome::SUCCEEDED, $dns->createZone('example.com')->result);
        self::assertSame(JobOutcome::SUCCEEDED, $dns->replaceRecordSet('example.com', 'www', RecordType::A, [$record('www')])->result);
        self::assertSame(JobOutcome::SUCCEEDED, $dns->replaceRecordSet('example.com', 'www', RecordType::A, [])->result);
        self::assertSame(JobOutcome::FAILED, $dns->replaceRecordSet('example.com', 'simulate-dns-refused', RecordType::A, [$record('simulate-dns-refused')])->result);
        self::assertSame(JobOutcome::RETRY, $dns->replaceRecordSet('example.com', 'simulate-dns-timeout', RecordType::A, [$record('simulate-dns-timeout')])->result);
        self::assertSame(JobOutcome::NEEDS_STAFF, $dns->replaceRecordSet('example.com', 'api', RecordType::A, [$record('www')])->result);
    }
}
