<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Domains\LookupCoverage;
use PaxofiCloud\Application\Domains\LookupHealth;
use PaxofiCloud\Application\Domains\LookupOutcome;
use PaxofiCloud\Application\Domains\LookupSelfTest;
use PaxofiCloud\Application\Domains\LookupSettings;
use PaxofiCloud\Application\Domains\RegistrarCheckHealth;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainSearchSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedLookups;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PHPUnit\Framework\TestCase;

/** Lookup coverage and health report (THREAT-MODEL-DOMAIN-SEARCH.md DS-26 b, DS-27, DS-29 to DS-31, DS-T27). */
final class LookupCoverageTest extends TestCase
{
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';

    private InMemoryRedis $redis;
    private LookupCoverage $coverage;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(2000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $costs = new InMemoryDomainCostStore();
        $costs->saveSnapshot('domainnameapi', ScriptedPriceFeed::list(['com' => 1000, 'ng' => 900]), null, new \DateTimeImmutable('2026-12-06T02:30:00Z'));
        // DX-16: go54, not the registrar-check provider, is the one selling these (Namecheap would only be compared).
        $costs->saveSnapshot('go54', ScriptedPriceFeed::list(['zz' => 900, 'yy' => 900, 'ww' => 900, 'br.com' => 900, 'eu.com' => 900]), null, new \DateTimeImmutable('2026-12-06T02:30:00Z'));
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable()), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-06T01:00:00Z'));
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-06T12:00:00Z'));
        $quotes = new ExtensionQuotes(['domainnameapi' => 'live', 'go54' => 'live'], $costs, $settings, $rates, $this->clock, new FixedOrderLevels());
        $lookups = new InMemoryDomainSearchSettingsStore();
        $lookups->saveLookup(new LookupSettings('yy', 'whois', 'whois.example.net'), 'x', new \DateTimeImmutable());
        $lookups->saveLookup(new LookupSettings('eu.com', 'whois', 'whois.centralnic.example'), 'x', new \DateTimeImmutable());
        $this->redis = new InMemoryRedis();
        $rdap = new class implements RdapDirectory {
            public function serverFor(string $tld): ?string
            {
                return $tld === 'com' ? 'https://rdap.verisign.com/com/v1' : null;
            }
        };
        $this->coverage = new LookupCoverage(
            new StaffAuthorizer($directory, AuditFixtures::trail()),
            $quotes,
            $lookups,
            $rdap,
            $this->redis,
            new LookupHealth($this->redis),
            new RegistrarCheckHealth($this->redis),
            $this->clock,
            'domainnameapi',
        );
    }

    public function testShowsEachExtensionsSourcesAndFlagsDnsOnly(): void
    {
        // The worker learned .ng's WHOIS server; IANA said .zz has none; nobody asked about .ww yet.
        $this->redis->set('pc:whois:server:last:ng', 'whois.nic.net.ng');
        $this->redis->setEx('pc:whois:server:fresh:ng', 600, '1');
        $this->redis->setEx('pc:whois:server:fresh:zz', 600, '1');
        (new LookupHealth($this->redis))->record([['ng', new LookupOutcome('whois', 'available', 'whois.nic.net.ng')]], $this->clock->now());

        $report = $this->coverage->report(self::FINANCE, AuditFixtures::client());
        $rows = array_column($report['extensions'], null, 'tld');

        self::assertSame(['br.com', 'com', 'eu.com', 'ng', 'ww', 'yy', 'zz'], array_keys($rows));
        self::assertSame(['rdap.verisign.com', null, false, true, false], [$rows['com']['rdap_server'], $rows['com']['whois_server'], $rows['com']['whois_asked'], $rows['com']['registrar'], $rows['com']['dns_only']]);
        self::assertSame(['whois.nic.net.ng', true], [$rows['ng']['whois_server'], $rows['ng']['registrar']]);
        self::assertSame(['source' => 'whois', 'server' => 'whois.nic.net.ng', 'at' => '2026-12-06T12:00:00+00:00'], $rows['ng']['last']);
        self::assertTrue($rows['zz']['dns_only'], 'no RDAP, IANA has no WHOIS, and the registrar check does not sell it');
        self::assertFalse($rows['ww']['dns_only'], 'WHOIS not asked yet is not the same as none');
        self::assertSame(['whois', 'whois.example.net', false], [$rows['yy']['mode'], $rows['yy']['whois_server'], $rows['yy']['dns_only']], 'a fixed server counts');
        self::assertSame('whois', $report['health'][0]['source'] ?? null);
        self::assertNull($report['self_test']);
        self::assertNull($report['registrar']);
    }

    /** DS-33: the parent's RDAP and learned WHOIS server do not cover names under a private extension. */
    public function testFlagsPrivateExtensionsAndCountsOnlyAStaffSetWhoisServer(): void
    {
        $this->redis->set('pc:whois:server:last:com', 'whois.verisign-grs.com');
        $this->redis->setEx('pc:privext:br.com', 600, '1');
        $this->redis->setEx('pc:privext:eu.com', 600, '1');

        $rows = array_column($this->coverage->report(self::FINANCE, AuditFixtures::client())['extensions'], null, 'tld');

        self::assertSame([true, 'rdap.verisign.com', null, true], [$rows['br.com']['private'], $rows['br.com']['rdap_server'], $rows['br.com']['whois_server'], $rows['br.com']['dns_only']]);
        self::assertSame([true, 'whois.centralnic.example', false], [$rows['eu.com']['private'], $rows['eu.com']['whois_server'], $rows['eu.com']['dns_only']]);
        self::assertSame([false, 'whois.verisign-grs.com'], [$rows['com']['private'], $rows['com']['whois_server']]);
    }

    public function testIncludesSelfTestResultsAndProgress(): void
    {
        $lookups = new ScriptedLookups(withNameservers: ['nic.com'], rdap: ['nic.com' => 'taken'], redis: $this->redis);
        (new LookupSelfTest($this->redis, static fn (): array => ['com', 'ng'], $lookups->checker(), $lookups->probe(), new InMemoryDomainSearchSettingsStore(), $this->clock))->runIfDue();

        $report = $this->coverage->report(self::FINANCE, AuditFixtures::client());
        $rows = array_column($report['extensions'], null, 'tld');

        self::assertSame(['started_at' => '2026-12-06T12:00:00+00:00', 'total' => 2, 'pending' => 0], $report['self_test']);
        self::assertSame('works', $rows['com']['self_test']['sources']['rdap']['verdict'] ?? null);
        self::assertNull($rows['zz']['self_test']);
    }

    public function testNeedsCatalogueView(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->coverage->report(self::SUPPORT, AuditFixtures::client());
    }
}
