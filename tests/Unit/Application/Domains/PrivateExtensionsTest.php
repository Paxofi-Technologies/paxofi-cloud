<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Contracts\DomainLookup;
use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Contracts\WhoisLookup;
use PaxofiCloud\Application\Domains\PrivateExtensions;
use PaxofiCloud\Application\Domains\RdapAvailability;
use PaxofiCloud\Application\Domains\WhoisAvailability;
use PaxofiCloud\Application\Domains\WhoisServerDirectory;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-SEARCH.md DS-33, DS-T30, DS-T31. */
final class PrivateExtensionsTest extends TestCase
{
    /** @var list<string> names sent to the parent's RDAP server */
    public array $rdapAsked = [];
    /** @var list<string> */
    public array $whoisAsked = [];
    /** @var array<string, 'available'|'taken'|'unknown'> */
    public array $rdap = ['br.com' => 'taken', 'com.ng' => 'available', 'paxofi.com.ng' => 'available'];

    private InMemoryRedis $redis;
    private ScriptedRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function directory(): RdapDirectory
    {
        return new class implements RdapDirectory {
            public function serverFor(string $tld): ?string
            {
                return ['com' => 'https://rdap.verisign.com/com/v1', 'ng' => 'https://rdap.nic.net.ng'][$tld] ?? null;
            }
        };
    }

    private function lookup(): DomainLookup
    {
        return new class ($this) implements DomainLookup {
            public function __construct(private PrivateExtensionsTest $test)
            {
            }

            public function check(string $domain, string $server): string
            {
                $this->test->rdapAsked[] = $domain;

                return $this->test->rdap[$domain] ?? 'unknown';
            }
        };
    }

    private function private(): PrivateExtensions
    {
        return new PrivateExtensions($this->directory(), $this->lookup(), $this->redis, $this->limiter);
    }

    private function whois(): WhoisAvailability
    {
        $lookup = new class ($this) implements WhoisLookup {
            public function __construct(private PrivateExtensionsTest $test)
            {
            }

            public function query(string $server, string $query): string
            {
                if ($server === WhoisServerDirectory::IANA) {
                    return "refer: whois.nic.{$query}\n";
                }
                $this->test->whoisAsked[] = $server . ' ' . $query;

                return "No match for {$query}\n";
            }
        };

        return new WhoisAvailability($lookup, new WhoisServerDirectory($lookup, $this->redis, $this->limiter), $this->limiter, $this->private());
    }

    public function testARegisteredExtensionIsPrivateAndTheAnswerIsCachedForAWeek(): void
    {
        $private = $this->private();

        self::assertTrue($private->isPrivate('br.com'));
        self::assertTrue($private->isPrivate('BR.COM'));
        self::assertSame(['br.com'], $this->rdapAsked, 'asked once, then cached; only the extension is sent');
        self::assertSame(PrivateExtensions::KNOWN_TTL, $this->redis->ttl[PrivateExtensions::key('br.com')]);
        self::assertTrue(PrivateExtensions::known($this->redis, 'br.com'));
    }

    public function testARegistrySecondLevelIsNotPrivate(): void
    {
        $private = $this->private();

        self::assertFalse($private->isPrivate('com.ng'));
        self::assertFalse(PrivateExtensions::known($this->redis, 'com.ng'));
        self::assertFalse($private->isPrivate('ng'), 'one label: never asked');
        self::assertFalse(PrivateExtensions::known($this->redis, 'ng'));
        self::assertFalse($private->isPrivate('com.zz'), 'no parent RDAP server: nothing to ask');
        self::assertSame(['com.ng'], $this->rdapAsked);
        self::assertNull(PrivateExtensions::known($this->redis, 'us.com'), 'not asked yet');
    }

    public function testAnUnansweredCheckCountsAsPrivateForFiveMinutes(): void
    {
        $private = $this->private();

        self::assertTrue($private->isPrivate('us.com'));
        self::assertSame(PrivateExtensions::UNKNOWN_TTL, $this->redis->ttl[PrivateExtensions::key('us.com')]);
        self::assertTrue($private->isPrivate('us.com'));
        self::assertSame(['us.com'], $this->rdapAsked);
        self::assertNull(PrivateExtensions::known($this->redis, 'us.com'), 'the report does not call it private yet');
    }

    public function testThePerServerLimitCountsAsPrivateWithoutCaching(): void
    {
        $private = $this->private();
        $key = 'domain_search:server:' . hash('sha256', 'https://rdap.verisign.com/com/v1');
        $this->limiter->hits[$key] = RdapAvailability::SERVER_PER_10_SECONDS;

        self::assertTrue($private->isPrivate('br.com'));
        self::assertSame([], $this->rdapAsked);
        self::assertNull($this->redis->get(PrivateExtensions::key('br.com')));
    }

    public function testRdapNeverAsksTheParentAboutNamesUnderAPrivateExtension(): void
    {
        $rdap = new RdapAvailability($this->directory(), $this->lookup(), $this->redis, $this->limiter, $this->private());

        $outcome = $rdap->lookup('paxofi.br.com', false);
        self::assertSame('not_used', $outcome->status);
        self::assertSame('rdap.private_extension', $outcome->reason);
        self::assertSame('unknown', $rdap->check('other.br.com'));

        self::assertSame('available', $rdap->check('paxofi.com.ng'), 'a registry second level is still asked');
        self::assertSame(['br.com', 'com.ng', 'paxofi.com.ng'], $this->rdapAsked);
    }

    public function testWhoisSkipsTheParentButKeepsAStaffSetServer(): void
    {
        $whois = $this->whois();

        $outcome = $whois->lookup('paxofi.br.com');
        self::assertSame('not_used', $outcome->status);
        self::assertSame('whois.private_extension', $outcome->reason);
        self::assertSame([], $this->whoisAsked);

        self::assertSame('available', $whois->check('paxofi.br.com', 'whois.centralnic.example'));
        self::assertSame(['whois.centralnic.example paxofi.br.com'], $this->whoisAsked);
    }
}
