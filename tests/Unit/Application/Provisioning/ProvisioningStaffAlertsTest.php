<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Application\Provisioning\WaitingJobs;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FailingRedis;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-41 to PV-47 / PV-T26 to PV-T30. */
final class ProvisioningStaffAlertsTest extends TestCase
{
    private const string ORDER = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private FixedProvisioningAlertStore $store;
    private InMemoryStaffDirectory $directory;
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private RecordingLogger $logger;
    private ScriptedRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->store = new FixedProvisioningAlertStore();
        $this->store->numbers[self::ORDER] = 'PXO-2026-000042';
        $this->directory = new InMemoryStaffDirectory();
        $this->member('op', 'operator@example.test', 'Olu Operator', StaffRole::ProvisioningOperator);
        $this->member('bi', 'billing@example.test', 'Bola Billing', StaffRole::Billing);
        $this->member('ma', 'manager@example.test', 'Ada Manager', StaffRole::SecurityAdmin);
        $this->member('su', 'support@example.test', 'Sam Support', StaffRole::Support);
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-12T10:00:00Z'));
        $this->logger = new RecordingLogger();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function member(string $id, string $email, string $name, StaffRole $role, string $status = 'active'): void
    {
        $staffId = str_repeat($id, 16);
        $this->directory->add($staffId, $status, $role);
        $this->directory->profiles[$staffId] = ['email' => $email, 'full_name' => $name];
    }

    private function alerts(?RedisClient $redis = null, ?RateLimiter $limiter = null): ProvisioningStaffAlerts
    {
        return new ProvisioningStaffAlerts(
            $this->store,
            $this->directory,
            $this->outbox,
            $redis ?? new InMemoryRedis(),
            $limiter ?? $this->limiter,
            new AuditTrail($this->audit, $this->clock, $this->logger),
            $this->clock,
            $this->logger,
        );
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $to = array_column($this->outbox->queued, 'to');
        sort($to);

        return $to;
    }

    /** @return list<string> */
    private function messages(): array
    {
        return array_column($this->logger->records, 'message');
    }

    /** Hosting HO-51, HO-64: the people who can act are told, once a day, with counts and codes only. */
    public function testHostingAlertsGoToThoseWhoCanAct(): void
    {
        $alerts = $this->alerts();
        $alerts->hostingSuspensionsHeld(11, 20);
        $alerts->hostingSuspensionsHeld(12, 20);
        self::assertSame(['billing@example.test', 'manager@example.test'], $this->recipients());
        self::assertSame(['name' => $this->outbox->queued[0]['parameters']['name'], 'wanted' => '11', 'running' => '20', 'time' => '2026-12-12T10:00:00Z'], $this->outbox->queued[0]['parameters']);

        $this->outbox->queued = [];
        $alerts->hostingStateNeedsStaff(self::ORDER, 'server_refused');
        $alerts->hostingStateNeedsStaff(self::ORDER, 'server_refused');
        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients());
        self::assertSame(['hosting_state', 'server_refused'], [$this->outbox->queued[0]['parameters']['alert'], $this->outbox->queued[0]['parameters']['code']]);
    }

    /** Hosting HO-78: once a day for each server, to those who can enter a token. */
    public function testATokenThatRunsOutIsAnnouncedOnceADayPerServer(): void
    {
        $alerts = $this->alerts();
        foreach (['a', 'a', 'b'] as $server) {
            $alerts->hostingTokenExpires(str_repeat($server, 32), 'Web ' . $server, '2026-12-10', -2);
        }
        // HO-88: the token for deleting has its own alert.
        $alerts->hostingTokenExpires(str_repeat('a', 32), 'Web a', '2026-12-10', -2, true);
        self::assertSame('delete', array_pop($this->outbox->queued)['parameters']['use'] ?? null);
        self::assertSame(['manager@example.test', 'manager@example.test'], $this->recipients());
        self::assertSame(['server' => 'Web a', 'expires_on' => '2026-12-10', 'days' => '0', 'use' => 'all'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(EmailTemplates::HOSTING_TOKEN_EXPIRES, $this->outbox->queued[0]['template']);
    }

    /** Deploy pipeline SA-1: once a day for each key, to those who can enter one. */
    public function testAKeyThatShouldBeReplacedIsAnnouncedOnceADay(): void
    {
        $alerts = $this->alerts();
        foreach ([ProviderConnection::Paystack, ProviderConnection::Paystack, ProviderConnection::Namecheap] as $provider) {
            $alerts->credentialReviewDue($provider, '2026-12-08', -4);
        }
        self::assertSame(['manager@example.test', 'manager@example.test'], $this->recipients());
        self::assertSame(['provider' => 'paystack', 'review_on' => '2026-12-08', 'days' => '-1'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(EmailTemplates::CREDENTIAL_REVIEW_DUE, $this->outbox->queued[0]['template']);
    }

    public function testAJobThatNeedsStaffEmailsTheOperatorsAndManagersWithCodesOnly(): void
    {
        $this->alerts()->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients(), 'PV-42 a: not Billing, not Support');
        $parameters = $this->outbox->queued[0]['parameters'];
        self::assertSame(EmailTemplates::ORDER_NEEDS_STAFF, $this->outbox->queued[0]['template']);
        unset($parameters['name']);
        self::assertSame([
            'alert' => 'job',
            'order' => 'PXO-2026-000042',
            'kind' => 'domain_register',
            'code' => 'loss_hold',
            'uncertain' => '0',
            'time' => '2026-12-12T10:00:00Z',
        ], $parameters, 'PV-43: order number and codes, no domain or customer');

        $event = $this->audit->events[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(AuditEventType::PROVISIONING_STAFF_ALERT, $event->type);
        self::assertSame(['alert' => 'job', 'order' => self::ORDER, 'code' => 'loss_hold', 'uncertain' => false, 'members' => 2], $event->details);
        self::assertContains('provisioning.staff_alert', $this->messages());
    }

    public function testACompensationThatNeedsStaffEmailsBillingAndManagers(): void
    {
        $this->alerts()->compensationNeedsStaff(self::ORDER, 'refund_exists');

        self::assertSame(['billing@example.test', 'manager@example.test'], $this->recipients(), 'PV-42 b');
        self::assertSame('compensation', $this->outbox->queued[0]['parameters']['alert']);
        self::assertSame('', $this->outbox->queued[0]['parameters']['kind']);
    }

    public function testAnUncertainJobSaysSo(): void
    {
        $this->alerts()->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'registration_unconfirmed', true);

        self::assertSame('1', $this->outbox->queued[0]['parameters']['uncertain']);
    }

    public function testOneAlertPerOrderAndTypePerDay(): void
    {
        $alerts = $this->alerts();
        $alerts->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);
        $alerts->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'cost_unknown', false);
        self::assertCount(2, $this->outbox->queued, 'a second stuck line on the same order sends nothing more (PV-44 1)');

        $alerts->compensationNeedsStaff(self::ORDER, 'refund_exists');
        self::assertCount(4, $this->outbox->queued, 'the compensation is a different alert type');

        $this->clock->advance('+1 day');
        $alerts->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);
        self::assertCount(6, $this->outbox->queued, 'a new UTC day may alert again');
    }

    public function testTheHourlyCapSuppressesAndLogs(): void
    {
        $alerts = $this->alerts();
        for ($i = 0; $i < ProvisioningStaffAlerts::HOURLY_CAP + 3; ++$i) {
            $order = sprintf('%032x', $i);
            $this->store->numbers[$order] = sprintf('PXO-2026-%06d', $i + 1);
            $alerts->jobNeedsStaff($order, JobKind::DomainRegister, 'registrar_unauthorised', false);
        }

        self::assertCount(ProvisioningStaffAlerts::HOURLY_CAP * 2, $this->outbox->queued, 'PV-44 2: 20 alerts, two members each');
        self::assertCount(3, array_keys($this->messages(), 'provisioning.staff_alert_suppressed', true));
        self::assertCount(ProvisioningStaffAlerts::HOURLY_CAP, $this->audit->events);
    }

    public function testNothingIsSentWhenRedisIsDown(): void
    {
        $this->alerts(new FailingRedis())->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);
        $this->alerts(new FailingRedis())->compensationNeedsStaff(self::ORDER, 'refund_exists');

        self::assertSame([], $this->outbox->queued, 'PV-44 3: a fault never becomes a flood');
        self::assertCount(2, array_keys($this->messages(), 'provisioning.staff_alert_failed', true));
    }

    public function testFailuresNeverThrow(): void
    {
        $limiter = new class implements RateLimiter {
            public function hit(string $key, int $limit, int $windowSeconds): int
            {
                throw new \RuntimeException('redis gone');
            }
        };
        $this->alerts(limiter: $limiter)->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);
        $this->alerts()->jobNeedsStaff('ffffffffffffffffffffffffffffffff', JobKind::DomainRegister, 'loss_hold', false);
        $this->alerts()->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'Provider said: no', false);

        self::assertSame([], $this->outbox->queued, 'PV-46: an unknown order or a free-text code sends nothing');
        self::assertCount(3, array_keys($this->messages(), 'provisioning.staff_alert_failed', true));
    }

    public function testOnlyActiveMembersAreEmailed(): void
    {
        $this->member('ex', 'left@example.test', 'Lee Left', StaffRole::ProvisioningOperator, 'disabled');

        $this->alerts()->jobNeedsStaff(self::ORDER, JobKind::DomainRegister, 'loss_hold', false);

        self::assertNotContains('left@example.test', $this->recipients(), 'PV-T30');
    }

    /** PV-55: a breaker that opens tells the operators once per registrar per day. */
    public function testARegistrarPauseAlertsTheOperatorsOnceADay(): void
    {
        $alerts = $this->alerts();
        $alerts->registrarUnavailable('go54', 300);
        $alerts->registrarUnavailable('go54', 600);

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients());
        self::assertSame(EmailTemplates::REGISTRAR_UNAVAILABLE, $this->outbox->queued[0]['template']);
        self::assertSame(['registrar' => 'go54', 'minutes' => '5', 'time' => '2026-12-12T10:00:00Z'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(['alert' => 'registrar', 'registrar' => 'go54', 'open_seconds' => 300, 'members' => 2], $this->audit->events[0]->details ?? null);

        $alerts->registrarUnavailable('domainnameapi', 61);
        self::assertSame('2', $this->outbox->queued[2]['parameters']['minutes'] ?? null, 'rounded up');

        $alerts->registrarUnavailable('Bad Name', 60);
        self::assertContains('provisioning.staff_alert_failed', $this->messages());
    }

    public function testAFailoverAlertsTheOperatorsOnceADayPerRegistrarThatIsDown(): void
    {
        $alerts = $this->alerts();
        $alerts->registrarFailover('domainnameapi', 'namecheap');
        $alerts->registrarFailover('domainnameapi', 'dynadot');

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients());
        self::assertSame(EmailTemplates::REGISTRAR_FAILOVER, $this->outbox->queued[0]['template']);
        self::assertSame(['from' => 'domainnameapi', 'to' => 'namecheap', 'time' => '2026-12-12T10:00:00Z'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(['alert' => 'failover', 'from' => 'domainnameapi', 'to' => 'namecheap', 'members' => 2], $this->audit->events[0]->details ?? null);
        self::assertCount(2, $this->outbox->queued, 'the second move of the day sends nothing');

        $alerts->registrarFailover('namecheap', 'dynadot');
        self::assertCount(4, $this->outbox->queued, 'another registrar down is a new alert');

        $alerts->registrarFailover('Bad Name', 'go54');
        self::assertContains('provisioning.staff_alert_failed', $this->messages());
    }

    public function testDomainRegistryFindingsAlertOncePerDomainAndFinding(): void
    {
        // PV-306, PV-307.
        $alerts = $this->alerts();
        $id = str_repeat('d', 32);
        $ours = new \DateTimeImmutable('2027-12-20T10:00:00Z');
        $alerts->domainRegistryFinding($id, 'example.com', 'namecheap', $ours, null);
        $alerts->domainRegistryFinding($id, 'example.com', 'namecheap', $ours, null);
        self::assertSame(EmailTemplates::DOMAIN_NOT_AT_REGISTRAR, $this->outbox->queued[0]['template']);
        self::assertSame(['domain' => 'example.com', 'registrar' => 'namecheap'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertCount(2, $this->outbox->queued, 'once a day for the same domain and finding');
        self::assertSame(['alert' => 'registry_gone', 'domain' => $id, 'registrar' => 'namecheap', 'members' => 2], $this->audit->events[0]->details ?? null);

        $alerts->domainRegistryFinding($id, 'example.com', 'namecheap', $ours, new \DateTimeImmutable('2028-12-20T00:00:00Z'));
        self::assertSame(EmailTemplates::DOMAIN_EXPIRY_DIFFERS, $this->outbox->queued[2]['template']);
        self::assertSame(['domain' => 'example.com', 'registrar' => 'namecheap', 'ours' => '2027-12-20', 'registry' => '2028-12-20'], array_diff_key($this->outbox->queued[2]['parameters'], ['name' => 1]));

        $alerts->domainRegistryFinding('not-an-id', 'example.com', 'namecheap', $ours, null);
        self::assertContains('provisioning.staff_alert_failed', $this->messages());
    }

    public function testARenewalNobodyPaidForAlertsOnce(): void
    {
        // THREAT-MODEL-EXISTING-DOMAINS.md ED-27.
        $alerts = $this->alerts();
        $id = str_repeat('e', 32);
        foreach ([$id, $id, 'not-an-id'] as $renewal) {
            $alerts->renewedWithoutPayment($renewal, 'example.com', 'namecheap', new \DateTimeImmutable('2027-01-02T00:00:00Z'), new \DateTimeImmutable('2028-01-02T00:00:00Z'));
        }
        self::assertCount(2, $this->outbox->queued, 'one for each member who can act');
        self::assertSame(EmailTemplates::DOMAIN_RENEWED_UNPAID, $this->outbox->queued[0]['template']);
        self::assertSame(['domain' => 'example.com', 'registrar' => 'namecheap', 'ours' => '2027-01-02', 'registry' => '2028-01-02'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(['alert' => 'renewed_unpaid', 'renewal' => $id, 'registrar' => 'namecheap', 'members' => 2], $this->audit->events[0]->details ?? null);
        self::assertContains('provisioning.staff_alert_failed', $this->messages());
    }

    public function testTheDailySummaryRunsOnceADayFromSevenUtcWhileJobsWait(): void
    {
        $this->store->waiting = new WaitingJobs(3, 1, new \DateTimeImmutable('2026-12-11T09:30:00Z'));
        $this->clock->setTo(new \DateTimeImmutable('2026-12-12T06:59:00Z'));
        $alerts = $this->alerts();

        self::assertFalse($alerts->dailySummary(), 'not before 07:00 UTC');
        self::assertSame(0, $this->store->summaryReads);

        $this->clock->setTo(new \DateTimeImmutable('2026-12-12T07:00:05Z'));
        self::assertTrue($alerts->dailySummary());
        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients());
        self::assertSame(EmailTemplates::ORDER_JOBS_WAITING, $this->outbox->queued[0]['template']);
        self::assertSame(['waiting' => '3', 'uncertain' => '1', 'since' => '2026-12-11T09:30:00Z', 'held' => '0', 'unread' => '0', 'flagged' => '0', 'stale_zones' => '0'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(['alert' => 'summary', 'waiting' => 3, 'uncertain_jobs' => 1, 'held_orders' => 0, 'unread_domains' => 0, 'flagged_records' => 0, 'stale_zones' => 0, 'members' => 2], $this->audit->events[0]->details ?? null);

        self::assertFalse($alerts->dailySummary());
        $this->clock->advance('+5 hours');
        self::assertFalse($alerts->dailySummary(), 'once a day');
        self::assertSame(1, $this->store->summaryReads);

        $this->clock->advance('+1 day');
        self::assertTrue($alerts->dailySummary());
    }

    public function testTheSummaryIsSharedBetweenWorkersAndSilentWhenNothingWaits(): void
    {
        $redis = new InMemoryRedis();
        $this->store->waiting = new WaitingJobs(2, 0, new \DateTimeImmutable('2026-12-12T08:00:00Z'));

        self::assertTrue($this->alerts($redis)->dailySummary());
        self::assertFalse($this->alerts($redis)->dailySummary(), 'a second worker finds today claimed');
        self::assertSame(1, $this->store->summaryReads);

        $this->outbox->queued = [];
        $this->store->waiting = new WaitingJobs(0, 0, null);
        $this->clock->advance('+1 day');
        self::assertFalse($this->alerts($redis)->dailySummary());
        self::assertSame([], $this->outbox->queued, 'no summary when nothing waits');

        // PV-308: domains not read for three days are enough on their own.
        $this->store->waiting = new WaitingJobs(0, 0, null, 0, 2);
        $this->clock->advance('+1 day');
        self::assertTrue($this->alerts($redis)->dailySummary());
        self::assertSame('2', $this->outbox->queued[0]['parameters']['unread'] ?? null);
    }

    public function testTheSummaryIgnoresTheHourlyCapAndSurvivesRedisFaults(): void
    {
        $this->store->waiting = new WaitingJobs(1, 0, new \DateTimeImmutable('2026-12-12T08:00:00Z'));
        for ($i = 0; $i < ProvisioningStaffAlerts::HOURLY_CAP + 1; ++$i) {
            $this->limiter->hit('provisioning-staff-alerts', ProvisioningStaffAlerts::HOURLY_CAP, 3600);
        }

        self::assertTrue($this->alerts()->dailySummary(), 'PV-45: not counted against the cap');
        self::assertFalse($this->alerts(new FailingRedis())->dailySummary());
        self::assertContains('provisioning.staff_alert_failed', $this->messages());
    }

    public function testAHeldOrderEmailsThoseWhoCanReleaseOrRefundItWithTheOrderNumberOnly(): void
    {
        $this->member('xx', 'old-billing@example.test', 'Old Billing', StaffRole::Billing, 'disabled');
        $this->alerts()->orderHeld(self::ORDER);

        self::assertSame(['billing@example.test', 'manager@example.test', 'operator@example.test'], $this->recipients(), 'PV-68: release, refund and managers; not Support, not disabled');
        self::assertSame(EmailTemplates::ORDER_NEEDS_STAFF, $this->outbox->queued[0]['template']);
        self::assertSame([
            'alert' => 'fraud_hold',
            'order' => 'PXO-2026-000042',
            'kind' => '',
            'code' => 'flagged_for_review',
            'uncertain' => '0',
            'time' => '2026-12-12T10:00:00Z',
        ], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]), 'PV-69: no reason, customer, domain or amount');
        self::assertSame(['alert' => 'fraud_hold', 'order' => self::ORDER, 'code' => 'flagged_for_review', 'uncertain' => false, 'members' => 3], $this->audit->events[0]->details ?? null);
    }

    public function testAHeldOrderIsAlertedOnceADayAndWithinTheHourlyCap(): void
    {
        $redis = new InMemoryRedis();
        $this->alerts($redis)->orderHeld(self::ORDER);
        $this->alerts($redis)->orderHeld(self::ORDER);
        self::assertCount(3, $this->outbox->queued, 'PV-69: one per order per type per day');

        $this->outbox->queued = [];
        for ($i = 0; $i < ProvisioningStaffAlerts::HOURLY_CAP; ++$i) {
            $this->limiter->hit('provisioning-staff-alerts', ProvisioningStaffAlerts::HOURLY_CAP, 3600);
        }
        $this->store->numbers['b1b2c3d4e5f60718293a4b5c6d7e8f90'] = 'PXO-2026-000043';
        $this->alerts($redis)->orderHeld('b1b2c3d4e5f60718293a4b5c6d7e8f90');
        self::assertSame([], $this->outbox->queued, 'shared cap');
        self::assertContains('provisioning.staff_alert_suppressed', $this->messages());

        $this->alerts(new FailingRedis())->orderHeld(self::ORDER);
        self::assertContains('provisioning.staff_alert_failed', $this->messages(), 'Redis down sends nothing and never throws');
    }

    public function testTheSummaryCountsHeldOrdersAndIsSentWhenOnlyOrdersAreHeld(): void
    {
        $this->clock->setTo(new \DateTimeImmutable('2026-12-12T07:10:00Z'));
        $this->store->waiting = new WaitingJobs(0, 0, null, 2);

        self::assertTrue($this->alerts()->dailySummary(), 'PV-70');
        self::assertSame(['waiting' => '0', 'uncertain' => '0', 'since' => '', 'held' => '2', 'unread' => '0', 'flagged' => '0', 'stale_zones' => '0'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
        self::assertSame(['alert' => 'summary', 'waiting' => 0, 'uncertain_jobs' => 0, 'held_orders' => 2, 'unread_domains' => 0, 'flagged_records' => 0, 'stale_zones' => 0, 'members' => 2], $this->audit->events[0]->details ?? null);
    }

    public function testAPrivacyChangeThatNeedsStaffEmailsOperatorsWithTheOrderNumberAndCodeOnly(): void
    {
        $this->alerts()->privacyChangeNeedsStaff(self::ORDER, 'privacy_refused');

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients(), 'PV-119: those who can act on it, and managers');
        self::assertSame([
            'alert' => 'privacy_change',
            'order' => 'PXO-2026-000042',
            'kind' => '',
            'code' => 'privacy_refused',
            'uncertain' => '0',
            'time' => '2026-12-12T10:00:00Z',
        ], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
    }

    public function testARestoreRequestTellsOperatorsAndManagersWithTheOrderAndCodeOnly(): void
    {
        $alerts = $this->alerts();
        $alerts->restoreRequested(self::ORDER);
        $alerts->restoreRequested(self::ORDER);

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients(), 'PV-231: once a day per order, to those who can act on it');
        self::assertSame([
            'alert' => 'restore_request',
            'order' => 'PXO-2026-000042',
            'kind' => '',
            'code' => 'restore_requested',
            'uncertain' => '0',
            'time' => '2026-12-12T10:00:00Z',
        ], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
    }

    public function testADnsChangeThatNeedsStaffEmailsOperatorsWithTheOrderNumberAndCodeOnly(): void
    {
        $this->alerts()->dnsChangeNeedsStaff(self::ORDER, 'dns_provider_unsupported');

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients());
        self::assertSame('dns_change', $this->outbox->queued[0]['parameters']['alert'] ?? null);
        self::assertSame('dns_provider_unsupported', $this->outbox->queued[0]['parameters']['code'] ?? null);
    }
}
