<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Domains\LookupOutcome;
use PaxofiCloud\Application\Domains\LookupSelfTest;
use PaxofiCloud\Tests\Support\InMemoryDomainSearchSettingsStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedLookups;
use PHPUnit\Framework\TestCase;

/** The daily nic.<extension> self-test (THREAT-MODEL-DOMAIN-SEARCH.md DS-27, DS-31, DS-T28). */
final class LookupSelfTestTest extends TestCase
{
    private MutableClock $clock;
    /** @var list<string> */
    private array $onSale = ['com', 'ng', 'com.ng', 'zz', 'a1', 'a2', 'a3'];

    private function selfTest(ScriptedLookups $lookups): LookupSelfTest
    {
        $this->clock ??= new MutableClock(new \DateTimeImmutable('2026-12-06T03:00:00Z'));

        return new LookupSelfTest($lookups->redis, fn (): array => $this->onSale, $lookups->checker(), $lookups->probe(), new InMemoryDomainSearchSettingsStore(), $this->clock);
    }

    public function testChecksSixExtensionsPerCallThroughEverySourceAndJudgesEach(): void
    {
        $lookups = new ScriptedLookups(
            withNameservers: ['nic.com'],
            rdap: ['nic.com' => 'taken', 'nic.ng' => 'available'],
            whois: ['nic.ng' => "Domain Name: nic.ng\n", 'nic.com.ng' => 'No match for nic.com.ng'],
            registrar: ['nic.com' => 'taken', 'nic.ng' => 'taken'],
        );
        $test = $this->selfTest($lookups);

        self::assertSame(6, $test->runIfDue());
        self::assertSame(['started_at' => '2026-12-06T03:00:00+00:00', 'total' => 7, 'pending' => 1], self::progress($lookups));
        self::assertContains('registrar nic.com,nic.ng,nic.com.ng,nic.zz,nic.a1,nic.a2', $lookups->asked, 'one bulk registrar call');

        $com = LookupSelfTest::result($lookups->redis, 'com');
        self::assertSame(['works', 'works', 'works', 'no_answer'], array_column($com['sources'] ?? [], 'verdict'), 'dns, registrar, rdap, whois (timeout)');
        self::assertSame('2026-12-06T03:00:00+00:00', $com['at'] ?? null);
        $ng = LookupSelfTest::result($lookups->redis, 'ng')['sources'] ?? [];
        self::assertSame('wrong', $ng['rdap']['verdict'] ?? null, 'RDAP said available while the registrar and WHOIS said taken');
        self::assertSame(['works', 'whois.nic.ng'], [$ng['whois']['verdict'] ?? null, $ng['whois']['server'] ?? null]);
        $comNg = LookupSelfTest::result($lookups->redis, 'com.ng')['sources'] ?? [];
        self::assertSame(['no_answer', 'no_answer', 'no_answer', 'no_test_name'], array_column($comNg, 'verdict'), 'nobody says taken: the test name is not registered');
        $zz = LookupSelfTest::result($lookups->redis, 'zz')['sources'] ?? [];
        self::assertSame(['none', 'none'], [$zz['rdap']['verdict'] ?? null, $zz['whois']['verdict'] ?? null]);

        self::assertSame(1, $test->runIfDue());
        self::assertSame(0, $test->runIfDue(), 'pass finished');
        self::assertSame(0, self::progress($lookups)['pending'] ?? null);
    }

    public function testANewPassStarts24HoursAfterTheLastStarted(): void
    {
        $lookups = new ScriptedLookups(registrar: []);
        $test = $this->selfTest($lookups);
        $test->runIfDue();
        $test->runIfDue();
        $this->onSale = ['com'];

        $this->clock->advance('+23 hours');
        self::assertSame(0, $test->runIfDue());
        $this->clock->advance('+1 hour');
        self::assertSame(1, $test->runIfDue(), 'the extension list is read again when a pass starts');
        self::assertSame(['started_at' => '2026-12-07T03:00:00+00:00', 'total' => 1, 'pending' => 0], self::progress($lookups));
    }

    public function testAnExtensionThatHitAServerLimitIsTriedOnceMoreAtTheEnd(): void
    {
        $lookups = new ScriptedLookups(registrar: null);
        $this->onSale = ['ng'];
        // Use up the WHOIS server's per-second budget before the test.
        foreach (range(1, 4) as $i) {
            $lookups->limiter->hit('whois:server:1:' . hash('sha256', 'whois.nic.ng'), 4, 1);
        }
        $test = $this->selfTest($lookups);

        self::assertSame(1, $test->runIfDue());
        self::assertNull(LookupSelfTest::result($lookups->redis, 'ng'), 'not judged on a rate limit');
        self::assertSame(1, self::progress($lookups)['pending'] ?? null);
        self::assertSame(1, $test->runIfDue());
        $result = LookupSelfTest::result($lookups->redis, 'ng');
        self::assertNotNull($result, 'second time it is recorded');
        self::assertSame('no_answer', $result['sources']['whois']['verdict'] ?? null);
        self::assertSame(0, self::progress($lookups)['pending'] ?? null);
    }

    public function testVerdictsAndDamagedResults(): void
    {
        self::assertSame(
            ['dns' => 'no_answer', 'registrar' => 'works', 'rdap' => 'reserved_name', 'whois' => 'none'],
            array_map(static fn (array $v): string => $v['verdict'], LookupSelfTest::verdicts([
                'dns' => new LookupOutcome('dns', 'unknown', reason: 'dns.no_ns'),
                'registrar' => new LookupOutcome('registrar', 'unavailable'),
                'rdap' => new LookupOutcome('rdap', 'available'),
                'whois' => new LookupOutcome('whois', 'not_used', reason: 'whois.no_server'),
            ])),
        );
        // DS-34 / DS-T32: any sign that the name is in use keeps the disagreement a wrong answer.
        self::assertSame(
            ['dns' => 'works', 'registrar' => 'works', 'rdap' => 'wrong', 'whois' => 'wrong'],
            array_map(static fn (array $v): string => $v['verdict'], LookupSelfTest::verdicts([
                'dns' => new LookupOutcome('dns', 'taken'),
                'registrar' => new LookupOutcome('registrar', 'taken'),
                'rdap' => new LookupOutcome('rdap', 'available'),
                'whois' => new LookupOutcome('whois', 'available'),
            ])),
        );
        self::assertSame(
            ['dns' => 'no_answer', 'registrar' => 'works', 'rdap' => 'wrong', 'whois' => 'works'],
            array_map(static fn (array $v): string => $v['verdict'], LookupSelfTest::verdicts([
                'dns' => new LookupOutcome('dns', 'unknown', reason: 'dns.no_ns'),
                'registrar' => new LookupOutcome('registrar', 'unavailable'),
                'rdap' => new LookupOutcome('rdap', 'available'),
                'whois' => new LookupOutcome('whois', 'taken'),
            ])),
        );
        self::assertSame(
            ['dns' => 'works', 'registrar' => 'wrong', 'rdap' => 'works', 'whois' => 'none'],
            array_map(static fn (array $v): string => $v['verdict'], LookupSelfTest::verdicts([
                'dns' => new LookupOutcome('dns', 'taken'),
                'registrar' => new LookupOutcome('registrar', 'available'),
                'rdap' => new LookupOutcome('rdap', 'taken'),
                'whois' => new LookupOutcome('whois', 'not_used'),
            ])),
            'a registrar that says available for a registered name is still wrong (.no)',
        );
        self::assertSame(
            ['dns' => 'no_answer', 'registrar' => 'works', 'rdap' => 'wrong'],
            array_map(static fn (array $v): string => $v['verdict'], LookupSelfTest::verdicts([
                'dns' => new LookupOutcome('dns', 'unknown', reason: 'dns.timeout'),
                'registrar' => new LookupOutcome('registrar', 'taken'),
                'rdap' => new LookupOutcome('rdap', 'available'),
            ])),
            'no DNS answer proves nothing: stays wrong',
        );
        $lookups = new ScriptedLookups();
        $lookups->redis->set('pc:lookupself:tld:ng', '{"at":"x","sources":{"dns":{"verdict":"great"},"rdap":{"verdict":"works","server":"127.0.0.1","reason":"<b>"}}}');
        self::assertSame(['at' => 'x', 'sources' => ['rdap' => ['verdict' => 'works', 'reason' => null, 'server' => null]]], LookupSelfTest::result($lookups->redis, 'ng'));
        self::assertNull(LookupSelfTest::result($lookups->redis, '../etc'));
    }

    /** @return array{started_at: string, total: int, pending: int}|null */
    private static function progress(ScriptedLookups $lookups): ?array
    {
        $state = LookupSelfTest::state($lookups->redis);

        return $state === null ? null : [
            'started_at' => (new \DateTimeImmutable('@' . $state['started']))->format(\DATE_ATOM),
            'total' => $state['total'],
            'pending' => count($state['pending']),
        ];
    }
}
