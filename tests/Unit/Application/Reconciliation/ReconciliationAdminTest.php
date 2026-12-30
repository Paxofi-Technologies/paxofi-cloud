<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Reconciliation;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Reconciliation\ReconciliationAdmin;
use PaxofiCloud\Application\Reconciliation\ReconciliationRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Source;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryReconciliationStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-RECONCILIATION.md RC-8 to RC-10, RC-12 (RC-T5, RC-T6, RC-T9). */
final class ReconciliationAdminTest extends TestCase
{
    private const string PAYMENT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'a2000000000000000000000000000002';
    private const string BILLING = 'b1000000000000000000000000000001';
    private const string OPERATOR = 'b2000000000000000000000000000002';
    private const string CATALOGUE = 'b3000000000000000000000000000003';
    private const string SUPPORT = 'b4000000000000000000000000000004';

    private InMemoryReconciliationStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private ScriptedRateLimiter $limiter;
    private ReconciliationAdmin $admin;
    private ClientContext $client;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-14T09:00:00Z'));
        $this->store = new InMemoryReconciliationStore();
        $now = $this->clock->now();
        foreach ([[self::PAYMENT, 'payments', 'payment_amount', 'open', true], [self::DOMAIN, 'domains', 'domain_expiry', 'solved', false]] as [$id, $area, $kind, $state, $critical]) {
            $this->store->differences[] = ['id' => $id, 'source' => 'x', 'area' => $area, 'label' => 'Paystack', 'kind' => $kind, 'subject' => 's', 'ours' => 'a', 'theirs' => 'b', 'critical' => $critical, 'state' => $state,
                'first_seen_at' => $now, 'last_seen_at' => $now, 'state_changed_at' => $now, 'changed_by' => null];
        }
        $directory = new InMemoryStaffDirectory();
        foreach ([self::BILLING => StaffRole::Billing, self::OPERATOR => StaffRole::ProvisioningOperator, self::CATALOGUE => StaffRole::Catalogue, self::SUPPORT => StaffRole::Support] as $id => $role) {
            $directory->add($id, 'active', $role);
        }
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $this->limiter = new ScriptedRateLimiter();
        $this->client = ClientContext::ip('192.0.2.1');
        $this->admin = new ReconciliationAdmin($this->store, new StaffAuthorizer($directory, $trail), $this->limiter, $this->clock, $trail);
    }

    private function reason(\Closure $action): string
    {
        try {
            $action();
        } catch (ReconciliationRefused $e) {
            return $e->reason . ($e->errors === [] ? '' : ':' . implode(',', array_map(static fn (string $k, string $v): string => $k . ' ' . $v, array_keys($e->errors), $e->errors)));
        } catch (StaffPermissionDenied) {
            return 'denied';
        }

        return 'done';
    }

    public function testThePageSaysWhatWasNotComparedLately(): void
    {
        $this->store->setSources(Area::Payments, [new Source('paystack', Area::Payments, 'Paystack'), new Source('flutterwave', Area::Payments, 'Flutterwave')]);
        $this->store->rows['paystack'] = ['tried_at' => $this->clock->now(), 'completed_at' => $this->clock->now()->modify('-37 hours'), 'code' => 'key_permission'] + $this->store->rows['paystack'];

        $page = $this->admin->overview(self::BILLING, $this->client, []);
        self::assertIsArray($page['sources']);
        self::assertSame([true, true], array_column($page['sources'], 'late'));
        self::assertSame([false, true], array_column($page['sources'], 'waiting'));
        self::assertSame(['open' => 1, 'critical' => 1], $page['counts']);
        self::assertIsArray($page['differences']);
        self::assertSame([self::PAYMENT], array_column($page['differences'], 'id'));
        self::assertSame([true], array_column($page['differences'], 'may_change'));
        self::assertTrue($page['may_check']);

        $page = $this->admin->overview(self::OPERATOR, $this->client, ['state' => 'open', 'area' => 'payments']);
        self::assertSame([false], array_column((array) $page['differences'], 'may_change'));
        self::assertFalse($this->admin->overview(self::CATALOGUE, $this->client, [])['may_check']);
        self::assertSame('denied', $this->reason(fn () => $this->admin->overview(self::SUPPORT, $this->client, [])));
        foreach ([['state' => 'x'], ['area' => 'x'], ['page' => '0']] as $query) {
            self::assertSame('validation_failed', $this->reason(fn () => $this->admin->overview(self::BILLING, $this->client, $query)));
        }
    }

    public function testOnlyTheRightRoleChangesARowAndSolvingNeedsANote(): void
    {
        $change = fn (string $staff, array $data): string => $this->reason(fn () => $this->admin->change($staff, $this->client, $data + ['id' => self::PAYMENT, 'from' => 'open', 'state' => 'seen']));

        self::assertSame('denied', $change(self::OPERATOR, []));
        self::assertSame('denied', $change(self::CATALOGUE, []));
        self::assertSame('denied', $change(self::BILLING, ['id' => self::DOMAIN]));
        self::assertSame('difference_not_found', $change(self::BILLING, ['id' => str_repeat('0', 32)]));
        self::assertSame('difference_not_found', $change(self::BILLING, ['id' => 'x']));
        self::assertSame('validation_failed:state invalid,note required', $change(self::BILLING, ['state' => 'deleted', 'from' => 'deleted']));
        self::assertSame('validation_failed:note required', $change(self::BILLING, ['state' => 'solved', 'note' => ' ']));
        self::assertSame('validation_failed:note required', $change(self::BILLING, ['state' => 'open']));
        self::assertSame('validation_failed:note invalid', $change(self::BILLING, ['note' => str_repeat('é', 1001)]));
        self::assertSame('validation_failed:note invalid', $change(self::BILLING, ['note' => "a\x07b"]));
        self::assertSame('difference_changed', $change(self::BILLING, ['from' => 'seen', 'state' => 'open']));
        self::assertSame([], $this->store->changes);

        self::assertSame('done', $change(self::BILLING, []));
        self::assertSame('done', $change(self::BILLING, ['state' => 'solved', 'note' => 'Refunded at Paystack.']));
        self::assertSame([[self::PAYMENT, 'open', 'seen', null, self::BILLING], [self::PAYMENT, 'open', 'solved', 'Refunded at Paystack.', self::BILLING]], $this->store->changes);
        $changed = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::RECONCILIATION_CHANGED));
        self::assertSame(['actor' => self::BILLING, 'difference' => self::PAYMENT, 'area' => 'payments', 'kind' => 'payment_amount', 'from' => 'open', 'to' => 'solved'], $changed[1]->details);
    }

    public function testCompareNowIsOnlyARequestAndRare(): void
    {
        $this->store->setSources(Area::Payments, [new Source('paystack', Area::Payments, 'Paystack')]);
        self::assertSame('denied', $this->reason(fn () => $this->admin->check(self::CATALOGUE, $this->client)));
        self::assertNull($this->store->rows['paystack']['requested_at']);
        self::assertSame('done', $this->reason(fn () => $this->admin->check(self::OPERATOR, $this->client)));
        self::assertNotNull($this->store->rows['paystack']['requested_at']);
        self::assertSame('compared_too_soon', $this->reason(fn () => $this->admin->check(self::BILLING, $this->client)));
    }
}
