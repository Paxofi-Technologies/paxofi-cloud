<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Provisioning\FulfilmentStarter;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-1 to PV-4 / PV-T1, PV-T4. */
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
}
