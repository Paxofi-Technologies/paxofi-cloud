<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Provisioning\FulfilmentStarter;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FailingRedis;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-1 to PV-4, PV-67 / PV-T1, PV-T4, PV-T45, PV-T47. */
final class FulfilmentStarterTest extends TestCase
{
    public function testPaidOrdersStartWithOneJobPerLineOnceAndFlaggedOrdersAreHeld(): void
    {
        $store = new InMemoryProvisioningJobStore();
        $audit = new InMemoryAuditLog();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-10T12:00:00Z'));
        $store->paid('o1', [1 => 'domain_register', 2 => 'domain_register']);
        $store->paid('o2', flagged: true);
        $store->paid('o3', openRefund: true);
        $store->paid('o4', invoicePaid: false);
        $starter = new FulfilmentStarter($store, $clock, AuditFixtures::trail($audit));

        self::assertSame(2, $starter->runOnce());
        self::assertSame(0, $starter->runOnce(), 'a second pass starts nothing (PV-T1)');

        self::assertSame(OrderStatus::Fulfilling, $store->orders['o1']['status']);
        self::assertSame(['o1-1', 'o1-2'], array_keys($store->jobs));
        self::assertSame([JobState::Queued, JobState::Queued], array_column($store->jobs, 'state'));
        self::assertSame(OrderStatus::FraudReview, $store->orders['o2']['status'], 'PV-3');
        self::assertSame([AuditEventType::ORDER_FRAUD_HOLD], $audit->types());
        self::assertSame(OrderStatus::Paid, $store->orders['o3']['status'], 'PV-2: a refund is open');
        self::assertSame(OrderStatus::Paid, $store->orders['o4']['status'], 'PV-2: the invoice is not paid');
    }

    /** PV-67 / PV-T45, PV-T47: a newly held order is alerted once, after the hold; others are not. */
    public function testANewlyHeldOrderIsAlertedToStaffOnce(): void
    {
        $store = new InMemoryProvisioningJobStore();
        $audit = new InMemoryAuditLog();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-10T12:00:00Z'));
        $store->paid('o9', flagged: true);
        $store->paid('o1', [1 => 'domain_register']);
        $numbers = new FixedProvisioningAlertStore();
        $numbers->numbers['o9'] = 'PXO-2026-000042';
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('op', 16), 'active', StaffRole::ProvisioningOperator);
        $directory->profiles[str_repeat('op', 16)] = ['email' => 'operator@example.test', 'full_name' => 'Olu Operator'];
        $outbox = new RecordingOutbox();
        $logger = new RecordingLogger();
        $trail = AuditFixtures::trail($audit);
        $alerts = new ProvisioningStaffAlerts($numbers, $directory, $outbox, new InMemoryRedis(), new ScriptedRateLimiter(), $trail, $clock, $logger);

        $starter = new FulfilmentStarter($store, $clock, $trail, $alerts);
        self::assertSame(2, $starter->runOnce());
        self::assertSame(0, $starter->runOnce());

        self::assertSame(OrderStatus::FraudReview, $store->orders['o9']['status']);
        self::assertCount(1, $outbox->queued);
        self::assertSame('fraud_hold', $outbox->queued[0]['parameters']['alert']);
        self::assertSame([AuditEventType::ORDER_FRAUD_HOLD, AuditEventType::PROVISIONING_STAFF_ALERT], $audit->types(), 'the hold is recorded before the alert');
    }

    public function testAnAlertFailureNeverChangesTheHold(): void
    {
        $store = new InMemoryProvisioningJobStore();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-10T12:00:00Z'));
        $store->paid('o2', flagged: true);
        $logger = new RecordingLogger();
        $trail = AuditFixtures::trail(new InMemoryAuditLog());
        $alerts = new ProvisioningStaffAlerts(new FixedProvisioningAlertStore(), new InMemoryStaffDirectory(), new RecordingOutbox(), new FailingRedis(), new ScriptedRateLimiter(), $trail, $clock, $logger);

        self::assertSame(1, (new FulfilmentStarter($store, $clock, $trail, $alerts))->runOnce());
        self::assertSame(OrderStatus::FraudReview, $store->orders['o2']['status']);
        self::assertContains('provisioning.staff_alert_failed', array_column($logger->records, 'message'));
    }
}
