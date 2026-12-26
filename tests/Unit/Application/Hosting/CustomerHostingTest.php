<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\CustomerHosting;
use PaxofiCloud\Application\Hosting\HostingOpenRefused;
use PaxofiCloud\Application\Hosting\HostingOpenWorker;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\CpanelLink;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Infrastructure\Hosting\SodiumHostingLinks;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryHostingOpenings;
use PaxofiCloud\Tests\Support\InMemoryHostingReadings;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryHostingServices;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedHostingAccounts;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Opening cPanel with a one-time link (THREAT-MODEL-HOSTING.md HO-16 to HO-18; H-01, H-03, H-04, H-08). */
final class CustomerHostingTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string SERVICE = 'cccccccccccccccccccccccccccccccc';

    private InMemoryHostingServices $services;
    private InMemoryHostingOpenings $openings;
    private InMemoryHostingServers $servers;
    private ScriptedHostingAccounts $accounts;
    private ScriptedRateLimiter $limiter;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        $this->services = new InMemoryHostingServices();
        $this->services->services[self::SERVICE] = new HostingService(self::SERVICE, self::ALICE, str_repeat('b', 32), 1, 'shop-test.com', str_repeat('d', 32), 'paxofi_starter', BillingCycle::Annual, str_repeat('5', 32), 'k3abcdef', ServiceState::Active, true);
        $this->openings = new InMemoryHostingOpenings();
        $this->servers = new InMemoryHostingServers();
        $this->servers->add(new HostingServer(str_repeat('5', 32), 'Web 1', 'web1.hosting.test', ServerState::Full, 10, 80), 'staff', $this->clock->now());
        $this->accounts = new ScriptedHostingAccounts();
        $this->limiter = new ScriptedRateLimiter();
        $this->audit = new InMemoryAuditLog();
    }

    private function hosting(): CustomerHosting
    {
        return new CustomerHosting($this->services, $this->openings, new SodiumHostingLinks(), $this->limiter, AuditFixtures::trail($this->audit), $this->clock, new InMemoryHostingReadings($this->services, $this->clock->now()), new InMemoryDomainPrivacyStore());
    }

    private function work(): int
    {
        return (new HostingOpenWorker($this->openings, $this->services, $this->servers, $this->accounts, new SodiumHostingLinks(), $this->clock))->runOnce();
    }

    /** @return array{request: string, key: string} */
    private function ask(string $app = 'cpanel'): array
    {
        return $this->hosting()->open(self::ALICE_ID, self::ALICE, AuditFixtures::client(), ['service_id' => self::SERVICE, 'app' => $app]);
    }

    /**
     * @param array{request: string, key: string} $asked
     * @return array{state: string, url: ?string, code: ?string}
     */
    private function answer(array $asked): array
    {
        return $this->hosting()->result(self::ALICE_ID, self::ALICE, AuditFixtures::client(), $asked);
    }

    /** @param \Closure(): mixed $call */
    private function assertRefused(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $reason);
        } catch (HostingOpenRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testTheLinkIsGivenOnceToTheBrowserThatAsked(): void
    {
        $asked = $this->ask('email');
        self::assertSame('waiting', $this->answer($asked)['state']);
        self::assertStringNotContainsString($asked['key'], serialize($this->openings->openings), 'the secret half is not kept');
        self::assertSame(1, $this->work());
        self::assertSame(['open:k3abcdef:email'], $this->accounts->calls);
        self::assertStringNotContainsString('cpsess', serialize($this->openings->openings), 'kept sealed only');

        $other = (new SodiumHostingLinks())->newKey()['secret'];
        $this->assertRefused(HostingOpenRefused::NOT_FOUND, fn () => $this->answer(['request' => $asked['request'], 'key' => $other]));
        $this->assertRefused(HostingOpenRefused::NOT_FOUND, fn () => $this->answer(['request' => $asked['request'], 'key' => 'nonsense']));

        self::assertSame(['state' => 'ready', 'url' => $this->accounts->link, 'code' => null], $this->answer($asked));
        self::assertSame('failed', $this->answer($asked)['state'], 'a second read is empty');
        self::assertSame([], $this->openings->openings);

        $events = $this->audit->events;
        self::assertSame([AuditEventType::HOSTING_OPENED, self::ALICE_ID, ['service' => self::SERVICE, 'app' => 'email']], [$events[0]->type, $events[0]->identityId, $events[0]->details]);
        self::assertStringNotContainsString('cpsess', serialize($events));
    }

    public function testAnotherAccountOrMemberGetsNothing(): void
    {
        $bob = str_repeat('9', 32);
        $this->assertRefused(HostingOpenRefused::NOT_FOUND, fn () => $this->hosting()->open($bob, $bob, AuditFixtures::client(), ['service_id' => self::SERVICE, 'app' => 'cpanel']));
        $asked = $this->ask();
        $this->work();
        self::assertSame('failed', $this->hosting()->result($bob, self::ALICE, AuditFixtures::client(), $asked)['state'], 'another member of the same account');
        self::assertSame('failed', $this->hosting()->result(self::ALICE_ID, $bob, AuditFixtures::client(), $asked)['state']);
        self::assertSame('ready', $this->answer($asked)['state']);
    }

    public function testALinkRunsOutAfterAMinute(): void
    {
        $asked = $this->ask();
        $this->work();
        $this->clock->advance('+60 seconds');
        self::assertSame(['state' => 'failed', 'url' => null, 'code' => 'expired'], $this->answer($asked));

        $late = $this->ask();
        $this->clock->advance('+61 seconds');
        self::assertSame(0, $this->work(), 'nobody waits for it any more');
        self::assertSame('failed', $this->answer($late)['state']);
        $this->clock->advance('+301 seconds');
        $this->work();
        self::assertSame([], $this->openings->openings);
    }

    public function testOnlyAnActiveServiceOpens(): void
    {
        $asked = $this->ask();
        $this->services->state(self::SERVICE, ServiceState::Suspended);
        $this->assertRefused(HostingOpenRefused::NOT_ACTIVE, fn () => $this->ask());
        $this->work();
        self::assertSame(HostingOpenRefused::NOT_ACTIVE, $this->answer($asked)['code'], 'suspended after the button was pressed');
        self::assertSame([], $this->accounts->calls);
    }

    public function testABadLinkOrSilentServerOpensNothing(): void
    {
        $this->accounts->link = 'https://evil.test:2083/cpsess1234567890/login/?session=abc';
        $asked = $this->ask();
        $this->work();
        self::assertSame(['state' => 'failed', 'url' => null, 'code' => 'link_refused'], $this->answer($asked));

        $this->accounts->faults['open'] = [new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE)];
        $asked = $this->ask();
        $this->work();
        self::assertSame('server_unavailable', $this->answer($asked)['code']);
    }

    public function testMalformedAndTooManyRequestsAreRefused(): void
    {
        $open = fn (array $input) => fn () => $this->hosting()->open(self::ALICE_ID, self::ALICE, AuditFixtures::client(), $input);
        foreach ([[], ['service_id' => self::SERVICE], ['service_id' => self::SERVICE, 'app' => 'root'], ['service_id' => 'x', 'app' => 'cpanel'], ['service_id' => self::SERVICE, 'app' => 'cpanel', 'user' => 'root']] as $input) {
            $this->assertRefused(HostingOpenRefused::MALFORMED, $open($input));
        }
        $this->assertRefused(HostingOpenRefused::MALFORMED, fn () => $this->hosting()->result(self::ALICE_ID, self::ALICE, AuditFixtures::client(), ['request' => 'x', 'key' => 'y']));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function links(): iterable
    {
        $path = '/cpsess1234567890/login/?session=k3abcdef%3aabc';
        yield 'good' => ['https://web1.hosting.test:2083' . $path, true];
        yield 'good, mailboxes' => ['https://web1.hosting.test:2083' . $path . '&app=Email_Accounts', true];
        yield 'http' => ['http://web1.hosting.test:2083' . $path, false];
        yield 'other host' => ['https://web1.hosting.test.evil.test:2083' . $path, false];
        yield 'user info' => ['https://web1.hosting.test:2083@evil.test:2083' . $path, false];
        yield 'user' => ['https://x@web1.hosting.test:2083' . $path, false];
        yield 'backslash' => ['https://evil.test\\@web1.hosting.test:2083' . $path, false];
        yield 'other port' => ['https://web1.hosting.test:2087' . $path, false];
        yield 'no port' => ['https://web1.hosting.test' . $path, false];
        yield 'other path' => ['https://web1.hosting.test:2083/redirect?session=a', false];
        yield 'fragment' => ['https://web1.hosting.test:2083' . $path . '#x', false];
        yield 'no session' => ['https://web1.hosting.test:2083/cpsess1234567890/login/', false];
        yield 'line break' => ['https://web1.hosting.test:2083' . $path . "\n", false];
        yield 'script' => ['javascript:alert(1)', false];
        yield 'too long' => ['https://web1.hosting.test:2083' . $path . str_repeat('a', 1000), false];
    }

    /** HO-17, H-04. */
    #[DataProvider('links')]
    public function testOnlyALinkToThatServersCpanelIsAccepted(string $link, bool $good): void
    {
        self::assertSame($good ? $link : null, CpanelLink::checked($link, 'web1.hosting.test'));
    }
}
