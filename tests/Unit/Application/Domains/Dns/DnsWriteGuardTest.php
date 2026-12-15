<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Dns\DnsWriteAction;
use PaxofiCloud\Application\Domains\Dns\DnsWriteGuard;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/** ADR-003 rule 10, domain management DM-1: only production with DNS_WRITES=enabled changes our DNS servers. */
final class DnsWriteGuardTest extends TestCase
{
    public function testWritesAreOnOnlyInProductionWithTheExplicitSetting(): void
    {
        self::assertTrue(DnsWriteGuard::writesEnabled('enabled', 'production'));
        self::assertFalse(DnsWriteGuard::writesEnabled('enabled', 'staging'), 'staging never writes, whatever the setting');
        self::assertFalse(DnsWriteGuard::writesEnabled('enabled', 'development'));
        self::assertFalse(DnsWriteGuard::writesEnabled('', 'production'), 'default is off');
        self::assertFalse(DnsWriteGuard::writesEnabled('true', 'production'));
        self::assertFalse(DnsWriteGuard::writesEnabled('Enabled', 'production'));
    }

    public function testEveryWriteIsRefusedAndAuditedWhenWritesAreOff(): void
    {
        $audit = new InMemoryAuditLog();
        $guard = new DnsWriteGuard(false, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-12-15T10:00:00Z')), new RecordingLogger()));

        foreach (DnsWriteAction::cases() as $action) {
            self::assertFalse($guard->allows($action, 'powerdns'), $action->value);
        }

        self::assertCount(count(DnsWriteAction::cases()), $audit->events);
        self::assertSame(['dns.write_refused'], array_values(array_unique($audit->types())));
        self::assertSame(['provider' => 'powerdns', 'action' => 'create_zone'], $audit->events[0]->details);
    }

    public function testAnEnabledGuardLetsWritesThroughWithoutAudit(): void
    {
        $audit = new InMemoryAuditLog();
        $guard = new DnsWriteGuard(true, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-12-15T10:00:00Z')), new RecordingLogger()));

        foreach (DnsWriteAction::cases() as $action) {
            self::assertTrue($guard->allows($action, 'powerdns'));
        }
        self::assertSame([], $audit->events);
    }
}
