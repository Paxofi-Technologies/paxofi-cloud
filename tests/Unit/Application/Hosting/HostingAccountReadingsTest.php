<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingSiteProbe;
use PaxofiCloud\Application\Hosting\HostingAccountReadings;
use PaxofiCloud\Application\Hosting\HostingReading;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Domain\Hosting\SiteDns;
use PaxofiCloud\Tests\Support\InMemoryHostingReadings;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryHostingServices;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedHostingAccounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Usage, where the domain points, and its certificate (THREAT-MODEL-HOSTING.md HO-19 to HO-21, HO-36, HO-37; H-21, H-22). */
final class HostingAccountReadingsTest extends TestCase implements HostingSiteProbe
{
    private const string SERVICE = 'cccccccccccccccccccccccccccccccc';
    private const string ADDRESS = '203.0.113.10';
    private const string KEY = 'v=DKIM1; k=rsa; p=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA;';

    private InMemoryHostingServices $services;
    private InMemoryHostingServers $servers;
    private InMemoryHostingReadings $readings;
    private ScriptedHostingAccounts $accounts;
    private MutableClock $clock;
    private bool $switch = true;
    /** @var list<string>|null */
    private ?array $found = [self::ADDRESS];
    private SiteCertificate $certificate;
    /** @var list<string> */
    private array $connected = [];

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        $this->services = new InMemoryHostingServices();
        $this->services->services[self::SERVICE] = new HostingService(self::SERVICE, str_repeat('a', 32), str_repeat('b', 32), 1, 'shop-test.com', str_repeat('d', 32), 'paxofi_starter', BillingCycle::Annual, str_repeat('5', 32), 'k3abcdef', ServiceState::Active, true);
        $this->servers = new InMemoryHostingServers();
        $this->servers->add(new HostingServer(str_repeat('5', 32), 'Web 1', 'web1.hosting.test', ServerState::Full, 10, 80), 'staff', $this->clock->now());
        $this->readings = new InMemoryHostingReadings($this->services, $this->clock->now());
        $this->accounts = new ScriptedHostingAccounts();
        $this->accounts->usage = self::usage(100);
        $this->accounts->mail = new HostedMail(self::ADDRESS, self::KEY);
        $this->certificate = SiteCertificate::valid('Test CA', new \DateTimeImmutable('2027-03-01T00:00:00Z'));
    }

    public function addresses(string $domain): ?array
    {
        return $this->found;
    }

    public function certificate(string $domain, string $address): SiteCertificate
    {
        $this->connected[] = $address;

        return $this->certificate;
    }

    private static function usage(int $disk, string $address = self::ADDRESS): HostingUsage
    {
        return new HostingUsage($disk, 10_240, 5, null, 2, 1, $address, 1);
    }

    private function read(?string $advance = null): HostingReading
    {
        if ($advance !== null) {
            $this->clock->advance($advance);
        }
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (OperatingSwitch $s): bool => $s === OperatingSwitch::HostingWrites && $this->switch);
        $job = new HostingAccountReadings($this->readings, $this->servers, $this->accounts, $this, new HostingWriteGuard(true, $switches), $this->clock);
        self::assertSame(1, $job->runOnce());

        return $this->readings->readings[self::SERVICE];
    }

    /** @return array{?int, ?string, string, ?string} disk, dns, minutes to the next look, certificate */
    private function shape(HostingReading $r): array
    {
        return [$r->usage?->diskMb, $r->dns?->value, (string) (($r->nextAt->getTimestamp() - $this->clock->now()->getTimestamp()) / 60), $r->certificate?->state];
    }

    public function testAReadyAccountIsReadEverySixHours(): void
    {
        $first = $this->read();
        self::assertSame([100, 'here', '360', 'valid'], $this->shape($first));
        self::assertSame(['usage:k3abcdef', 'mail:shop-test.com'], $this->accounts->calls, 'a valid certificate is not asked for again');
        self::assertSame([
            'usage' => ['disk_mb' => 100, 'disk_limit_mb' => 10_240, 'bandwidth_mb' => 5, 'bandwidth_limit_mb' => null, 'mailboxes' => 2, 'databases' => 1, 'websites' => 2, 'read_at' => '2026-12-26T12:00:00+00:00', 'old' => false],
            'site' => ['address' => self::ADDRESS, 'mail' => ['spf' => 'v=spf1 ip4:203.0.113.10 ~all', 'dkim' => self::KEY], 'dns' => 'here', 'checked_at' => '2026-12-26T12:00:00+00:00', 'certificate' => 'valid', 'certificate_issuer' => 'Test CA', 'certificate_expires_at' => '2027-03-01T00:00:00+00:00'],
        ], $first->toArray($this->clock->now()));
        self::assertNull($this->readings->due($this->clock->now()->modify('+5 hours'), true));
        self::assertNull($this->readings->due($this->clock->now()->modify('+7 hours'), false), 'a real service is never read from the simulated server');
    }

    /** HO-37, H-21: nothing connects to an address the domain's owner chose. */
    public function testADomainElsewhereIsLookedAtSoonAndNeverConnectedTo(): void
    {
        $this->found = ['198.51.100.7'];
        self::assertSame([100, 'elsewhere', '30', null], $this->shape($this->read()));
        $this->found = [];
        self::assertSame([100, 'none', '30', null], $this->shape($this->read('+30 minutes')));
        self::assertSame(['usage:k3abcdef', 'mail:shop-test.com'], $this->accounts->calls, 'usage is still read every 6 hours only');
        self::assertSame([], $this->connected);
        // After a week a domain left elsewhere is no longer looked at every half hour.
        self::assertSame([100, 'none', '360', null], $this->shape($this->read('+8 days')));
    }

    /** HO-20: one request a day, and only while hosting changes are on. */
    public function testACertificateIsAskedForOnceADay(): void
    {
        $this->certificate = SiteCertificate::notValid();
        $this->switch = false;
        $asked = [$this->read()->certificateAskedAt];
        $this->switch = true;
        $this->accounts->faults['certificate'] = [new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE)];
        $asked[] = $this->read('+30 minutes')->certificateAskedAt;
        $asked[] = $this->read('+30 minutes')->certificateAskedAt?->format('H:i');
        $asked[] = $this->read('+30 minutes')->certificateAskedAt?->format('H:i');
        self::assertSame([null, null, '13:00', '13:00'], $asked);
        self::assertCount(2, array_filter($this->accounts->calls, static fn (string $c): bool => $c === 'certificate:k3abcdef'));
        self::assertSame(['not_valid', '30'], [$this->read('+24 hours')->certificate?->state, $this->shape($this->readings->readings[self::SERVICE])[2]]);
        self::assertCount(3, array_filter($this->accounts->calls, static fn (string $c): bool => $c === 'certificate:k3abcdef'));
    }

    /** HO-36: what was read before stays, with its own time. */
    public function testAFailureKeepsTheLastGoodReading(): void
    {
        $this->read();
        $this->accounts->usage = self::usage(200);
        $this->accounts->faults['usage'] = [new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE)];
        $this->found = null;
        $failed = $this->read('+6 hours');
        self::assertSame([100, 'here', '30', 'valid'], $this->shape($failed));
        self::assertSame(['unreachable', '12:00', '12:00'], [$failed->usageCode, $failed->usageReadAt?->format('H:i'), $failed->dnsCheckedAt?->format('H:i')]);
        self::assertTrue($failed->toArray($this->clock->now()->modify('+8 hours'))['usage']['old'] ?? null);
        self::assertStringNotContainsString('unreachable', (string) json_encode($failed->toArray($this->clock->now())), 'the customer sees no fault code');
        $again = $this->read('+30 minutes');
        self::assertSame([200, null], [$again->usage?->diskMb, $again->usageCode]);
    }

    /** HO-79: the email records are extra; without them the usage still counts, and a new account is asked again soon. */
    public function testTheEmailRecordsAreReadWithTheUsageAndAskedForAgainWhileNew(): void
    {
        $this->accounts->mail = null;
        $without = $this->read();
        self::assertSame([[100, 'here', '30', 'valid'], null, null], [$this->shape($without), $without->mail, $without->usageCode]);
        $this->accounts->mail = new HostedMail(self::ADDRESS, null);
        self::assertSame([self::ADDRESS, null], [$this->read('+30 minutes')->mail?->sender, $this->readings->readings[self::SERVICE]->mail?->key]);
        $this->accounts->mail = new HostedMail(self::ADDRESS, self::KEY);
        $with = $this->read('+30 minutes');
        self::assertSame([self::KEY, '360'], [$with->mail?->key, $this->shape($with)[2]]);
        $this->accounts->faults['mail'] = [new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE)];
        self::assertSame(self::KEY, $this->read('+6 hours')->mail?->key, 'what was read before stays');
        $this->accounts->mail = null;
        self::assertSame('360', $this->shape($this->read('+8 days'))[2]);
    }

    /** H-37: these values end up in customers' DNS. */
    public function testEmailRecordsOutsideTheirFormAreRefused(): void
    {
        $refused = 0;
        foreach ([['10.0.0.5', null], ['8.8.8.8 include:evil.test', null], ['2001:db8::1', null], [self::ADDRESS, ''], [self::ADDRESS, 'v=spf1 +all'], [self::ADDRESS, self::KEY . ' x'], [self::ADDRESS, "v=DKIM1; p=\n"]] as [$sender, $key]) {
            try {
                new HostedMail($sender, $key);
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }
        self::assertSame(7, $refused);
    }

    public function testAnAnswerOutOfBoundsIsNotKept(): void
    {
        $this->accounts->usage = null;
        $reading = $this->read();
        self::assertSame([null, null, '30', null], $this->shape($reading));
        self::assertSame(['bad_answer', ['usage' => null, 'site' => null]], [$reading->usageCode, $reading->toArray($this->clock->now())]);
    }

    /** @return iterable<string, array{int, int, int, string}> */
    public static function badUsage(): iterable
    {
        yield 'negative' => [-1, 0, 0, self::ADDRESS];
        yield 'too large' => [2_000_000_000, 0, 0, self::ADDRESS];
        yield 'negative count' => [1, -1, 0, self::ADDRESS];
        yield 'too many' => [1, 0, 2_000_000, self::ADDRESS];
        yield 'private address' => [1, 0, 0, '10.0.0.5'];
        yield 'loopback' => [1, 0, 0, '127.0.0.1'];
        yield 'text' => [1, 0, 0, 'web1.hosting.test'];
        yield 'IPv6' => [1, 0, 0, '2001:db8::1'];
    }

    /** H-22: the address ends up in customers' DNS, so it must be one public IPv4 address. */
    #[DataProvider('badUsage')]
    public function testUsageOutsideTheBoundsIsRefused(int $disk, int $mailboxes, int $databases, string $address): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HostingUsage($disk, null, 0, null, $mailboxes, $databases, $address);
    }

    public function testOneForeignAddressIsElsewhere(): void
    {
        self::assertSame([SiteDns::None, SiteDns::Here, SiteDns::Elsewhere, SiteDns::Elsewhere], [
            SiteDns::compare([], self::ADDRESS),
            SiteDns::compare([self::ADDRESS], self::ADDRESS),
            SiteDns::compare([self::ADDRESS, '2001:db8::1'], self::ADDRESS),
            SiteDns::compare(['198.51.100.7'], self::ADDRESS),
        ]);
    }
}
