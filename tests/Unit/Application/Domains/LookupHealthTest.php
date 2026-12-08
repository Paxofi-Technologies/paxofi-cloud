<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Domains\LookupHealth;
use PaxofiCloud\Application\Domains\LookupOutcome;
use PaxofiCloud\Application\Domains\WhoisUnavailable;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PHPUnit\Framework\TestCase;

/** Lookup health and the last answer per extension (THREAT-MODEL-DOMAIN-SEARCH.md DS-29, DS-30, DS-T27). */
final class LookupHealthTest extends TestCase
{
    public function testCountsPerSourceAndServerOverTheLast24Hours(): void
    {
        $redis = new InMemoryRedis();
        $health = new LookupHealth($redis);
        $at = new \DateTimeImmutable('2026-12-06T10:15:00Z');

        $health->record([
            ['ng', new LookupOutcome('whois', 'available', 'whois.nic.net.ng')],
            ['com.ng', new LookupOutcome('whois', 'unknown', 'whois.nic.net.ng', WhoisUnavailable::TIMEOUT)],
            ['com', new LookupOutcome('rdap', 'taken', 'rdap.verisign.com')],
            ['xyz', new LookupOutcome('rdap', 'not_used', reason: 'rdap.no_server')],
        ], $at);
        $health->record([
            ['ng', new LookupOutcome('whois', 'unknown', 'whois.nic.net.ng', 'whois.rate_limited')],
            ['com', new LookupOutcome('dns', 'taken')],
        ], $at->modify('+3 hours'));
        // 25 hours later than the first: outside the window.
        $health->record([['com', new LookupOutcome('rdap', 'unknown', 'rdap.verisign.com', 'rdap.no_answer')]], $at->modify('-25 hours'));

        $rows = $health->summary($at->modify('+3 hours'));

        self::assertSame([
            ['source' => 'dns', 'server' => null, 'answered' => 1, 'unknown' => 0, 'failed' => 0, 'last_failure' => null, 'last_failure_at' => null],
            ['source' => 'rdap', 'server' => 'rdap.verisign.com', 'answered' => 1, 'unknown' => 0, 'failed' => 0, 'last_failure' => null, 'last_failure_at' => null],
            ['source' => 'whois', 'server' => 'whois.nic.net.ng', 'answered' => 1, 'unknown' => 1, 'failed' => 1, 'last_failure' => 'whois.rate_limited', 'last_failure_at' => '2026-12-06T13:15:00+00:00'],
        ], $rows);
    }

    public function testRemembersTheLastConclusiveSourcePerExtensionWithoutNames(): void
    {
        $redis = new InMemoryRedis();
        $health = new LookupHealth($redis);
        $at = new \DateTimeImmutable('2026-12-06T10:15:00Z');

        $health->record([
            ['ng', new LookupOutcome('rdap', 'unknown', 'rdap.nic.net.ng', 'rdap.no_answer')],
            ['ng', new LookupOutcome('whois', 'available', 'whois.nic.net.ng')],
        ], $at);

        self::assertSame(['source' => 'whois', 'server' => 'whois.nic.net.ng', 'at' => '2026-12-06T10:15:00+00:00'], $health->lastAnswer('ng'));
        self::assertNull($health->lastAnswer('com'));
        self::assertNull($health->lastAnswer('../x'));
        foreach (['pc:lookup:health:2026120610', 'pc:lookup:last:ng'] as $key) {
            self::assertStringNotContainsString('paxofi', (string) $redis->get($key));
        }
    }

    public function testIgnoresDamagedStoredValues(): void
    {
        $redis = new InMemoryRedis();
        $redis->set('pc:lookup:health:2026120610', '{"x":{"source":"ftp"},"dns|":{"source":"dns","answered":"lots","server":"10.0.0.1"}}');
        $redis->set('pc:lookup:last:ng', '{"source":"telnet","at":"now"}');
        $health = new LookupHealth($redis);

        self::assertSame([
            ['source' => 'dns', 'server' => null, 'answered' => 0, 'unknown' => 0, 'failed' => 0, 'last_failure' => null, 'last_failure_at' => null],
        ], $health->summary(new \DateTimeImmutable('2026-12-06T10:30:00Z')));
        self::assertNull($health->lastAnswer('ng'));
    }
}
