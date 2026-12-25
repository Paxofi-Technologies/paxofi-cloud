<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\DomainLookupTest;
use PaxofiCloud\Application\Domains\DomainLookupTestWorker;
use PaxofiCloud\Application\Domains\DomainSearchChangeRefused;
use PaxofiCloud\Application\Domains\LookupSettings;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainSearchSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedLookups;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Staff "Test a lookup" (THREAT-MODEL-DOMAIN-SEARCH.md DS-28, DS-T24, DS-T25, DS-T26). */
final class DomainLookupTestTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string OTHER = 'd0000000000000000000000000000000';
    private const string FINANCE = 'f0000000000000000000000000000000';

    private ScriptedLookups $lookups;
    private InMemoryAuditLog $audit;
    private InMemoryDomainSearchSettingsStore $settings;
    private ScriptedRateLimiter $staffLimiter;
    private DomainLookupTest $web;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::OTHER, 'active', StaffRole::Catalogue);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $costs = new InMemoryDomainCostStore();
        // Offered by a registrar but not priced: still testable.
        $costs->saveSnapshot('domainnameapi', ScriptedPriceFeed::list(['com' => 1000, 'ng' => 900, 'com.ng' => 900]), null, new \DateTimeImmutable('2026-12-06T02:30:00Z'));
        $quotes = new ExtensionQuotes(['domainnameapi' => 'live'], $costs, new InMemoryExtensionSettingsStore(), new InMemoryFxRateStore(), new MutableClock(new \DateTimeImmutable('2026-12-06T10:00:00Z')), new FixedOrderLevels());
        $this->lookups = new ScriptedLookups(
            withNameservers: ['nic.ng'],
            rdap: ['paxofi.ng' => 'available'],
            whois: ['paxofi.ng' => "% NiRA\nNo match for paxofi.ng\n\e[31mred\e[0m\u{202E}evil\r\n<script>alert(1)</script>\n"],
            registrar: ['paxofi.ng' => 'available'],
        );
        $this->audit = new InMemoryAuditLog();
        $this->settings = new InMemoryDomainSearchSettingsStore();
        $this->staffLimiter = new ScriptedRateLimiter();
        $trail = AuditFixtures::trail($this->audit);
        $this->web = new DomainLookupTest(new StaffAuthorizer($directory, $trail), $quotes, $this->settings, $this->lookups->redis, $this->staffLimiter, $trail);
    }

    private function worker(): DomainLookupTestWorker
    {
        return new DomainLookupTestWorker($this->lookups->redis, $this->lookups->checker(), $this->lookups->probe(), $this->settings);
    }

    public function testAsksEverySourceInTheWorkerAndShowsTheReplyAsPlainText(): void
    {
        $this->settings->saveLookup(new LookupSettings('ng', 'rdap'), self::CATALOGUE, new \DateTimeImmutable());
        $id = $this->web->request(self::CATALOGUE, AuditFixtures::client(), ' Paxofi.NG. ');
        self::assertSame(['status' => 'pending'], $this->web->result(self::CATALOGUE, AuditFixtures::client(), $id));
        self::assertSame([], $this->lookups->asked, 'the web tier asks nobody');

        self::assertSame(1, $this->worker()->runOnce());
        $result = $this->web->result(self::CATALOGUE, AuditFixtures::client(), $id);

        self::assertSame('done', $result['status']);
        self::assertSame('paxofi.ng', $result['domain']);
        self::assertSame('rdap', $result['mode'], 'every source is asked whatever the mode, and the mode is shown');
        $sources = array_column($result['sources'], null, 'source');
        self::assertSame(['dns', 'registrar', 'rdap', 'whois'], array_keys($sources));
        self::assertSame(['unknown', 'dns.no_ns'], [$sources['dns']['status'], $sources['dns']['reason']]);
        self::assertSame('available', $sources['registrar']['status']);
        self::assertSame(['available', 'rdap.nic.net.ng'], [$sources['rdap']['status'], $sources['rdap']['server']]);
        self::assertSame(['available', 'whois.nic.ng'], [$sources['whois']['status'], $sources['whois']['server']]);
        $reply = (string) $sources['whois']['reply'];
        self::assertStringContainsString("No match for paxofi.ng\n[31mred[0mevil\n<script>", $reply, 'escape, bidi override and CR removed; markup stays text for React to escape');
        self::assertNull($sources['rdap']['reply']);
        self::assertNull($this->lookups->redis->get('pc:domain_search:' . hash('sha256', 'paxofi.ng')), 'the customer cache is not written');
    }

    public function testOnlyTheAskerCanReadTheAnswerAndOnlyOnce(): void
    {
        $id = $this->web->request(self::CATALOGUE, AuditFixtures::client(), 'paxofi.ng');
        $this->worker()->runOnce();

        self::assertSame(['status' => 'expired'], $this->web->result(self::OTHER, AuditFixtures::client(), $id));
        self::assertSame('done', $this->web->result(self::CATALOGUE, AuditFixtures::client(), $id)['status']);
        self::assertSame(['status' => 'expired'], $this->web->result(self::CATALOGUE, AuditFixtures::client(), $id), 'deleted once read');
        self::assertSame(['status' => 'expired'], $this->web->result(self::CATALOGUE, AuditFixtures::client(), 'not-an-id'));
    }

    public function testAuditsTheExtensionAndModeButNeverTheName(): void
    {
        $this->web->request(self::CATALOGUE, AuditFixtures::client(), 'paxofi.com.ng');

        $event = end($this->audit->events);
        self::assertNotFalse($event);
        self::assertSame(AuditEventType::DOMAIN_LOOKUP_TESTED, $event->type);
        self::assertSame(['actor' => self::CATALOGUE, 'tld' => 'com.ng', 'mode' => 'auto'], $event->details);
    }

    public function testNeedsCatalogueManageAndValidNamesInOfferedExtensions(): void
    {
        try {
            $this->web->request(self::FINANCE, AuditFixtures::client(), 'paxofi.ng');
            self::fail('catalogue.view is not enough');
        } catch (StaffPermissionDenied) {
        }
        foreach ([42, '', 'paxofi', '-bad.ng', "paxofi.ng\r\nhelp", 'a b.ng', 'paxofi.ng:43'] as $bad) {
            try {
                $this->web->request(self::CATALOGUE, AuditFixtures::client(), $bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (DomainSearchChangeRefused $e) {
                self::assertSame(DomainSearchChangeRefused::INVALID, $e->reason);
            }
        }
        foreach (['paxofi.xyz', '10.0.0.1'] as $unsold) {
            try {
                $this->web->request(self::CATALOGUE, AuditFixtures::client(), $unsold);
                self::fail('no registrar offers this extension');
            } catch (DomainSearchChangeRefused $e) {
                self::assertSame(DomainSearchChangeRefused::NOT_ON_SALE, $e->reason);
            }
        }
        self::assertSame(0, $this->lookups->redis->length(DomainLookupTest::QUEUE));
    }

    public function testLimitsEachStaffMemberAndTheQueue(): void
    {
        foreach (range(1, DomainLookupTest::PER_MINUTE) as $i) {
            $this->web->request(self::CATALOGUE, AuditFixtures::client(), "paxofi{$i}.com");
        }
        try {
            $this->web->request(self::CATALOGUE, AuditFixtures::client(), 'paxofi.com');
            self::fail('eleventh test in a minute');
        } catch (DomainSearchChangeRefused $e) {
            self::assertSame([DomainSearchChangeRefused::THROTTLED, 60], [$e->reason, $e->retryAfter]);
        }
        foreach (range(1, DomainLookupTest::MAX_QUEUE - DomainLookupTest::PER_MINUTE) as $i) {
            $this->lookups->redis->pushLeft(DomainLookupTest::QUEUE, str_repeat('a', 32));
        }
        try {
            $this->web->request(self::OTHER, AuditFixtures::client(), 'paxofi.com');
            self::fail('queue full');
        } catch (DomainSearchChangeRefused $e) {
            self::assertSame(DomainSearchChangeRefused::THROTTLED, $e->reason);
        }
    }

    public function testWithoutARegistrarConnectionTheRegistrarIsNotUsed(): void
    {
        $this->lookups->registrar = null;
        $id = $this->web->request(self::CATALOGUE, AuditFixtures::client(), 'paxofi.ng');
        $this->worker()->runOnce();

        $sources = array_column($this->web->result(self::CATALOGUE, AuditFixtures::client(), $id)['sources'] ?? [], null, 'source');
        self::assertSame(['not_used', 'registrar.not_connected'], [$sources['registrar']['status'], $sources['registrar']['reason']]);
    }

    public function testTheWorkerSkipsDamagedJobs(): void
    {
        $this->lookups->redis->pushLeft(DomainLookupTest::QUEUE, 'not-an-id');
        $this->lookups->redis->pushLeft(DomainLookupTest::QUEUE, str_repeat('b', 32));
        $this->lookups->redis->setEx(DomainLookupTest::jobKey(str_repeat('b', 32)), 60, '{"domain":"x.ng\r\n","staff":"s"}');

        self::assertSame(0, $this->worker()->runOnce());
        self::assertSame([], $this->lookups->asked);
    }
}
