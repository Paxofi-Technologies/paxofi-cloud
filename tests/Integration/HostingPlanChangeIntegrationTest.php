<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PDOException;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Tests\Support\AuditFixtures;

/** Changing the plan of a hosting service on MySQL (migration 0082; THREAT-MODEL-HOSTING.md HO-40 to HO-43; H-23 to H-26). */
final class HostingPlanChangeIntegrationTest extends HostingIntegrationTestCase
{
    /** H-23, H-25: pay the difference for the days left, then get the plan; moving back gives the same amount as credit. */
    public function testALargerPlanIsPaidForThenAppliedAndASmallerOneGivesCredit(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(100);
        $options = $this->changes->options(self::ALICE, $id);
        self::assertSame(['Starter', 265, null, null], [$options['plan'], $options['days_left'], $options['problem'], $options['change']]);
        self::assertIsArray($options['plans']);
        self::assertSame(['business', 'pro'], array_column($options['plans'], 'plan'));

        // 3,000,000 x 265 / 365, plus 7.5 % VAT.
        [$orderId, $pay, $credit] = $this->move($id, 'business');
        self::assertSame([2_178_082 + 163_356, 0], [$pay, $credit]);
        self::assertIsString($orderId);
        self::assertSame('ordered', $this->change($id)['state']);
        self::assertSame('Starter', $this->services->listFor(self::ALICE)[0]['plan'], 'nothing before payment');
        $this->work();
        self::assertSame('Starter', $this->services->listFor(self::ALICE)[0]['plan']);
        self::assertSame('plan_change_pending', self::refusal(fn (): array => $this->changes->ask(self::ALICE_ID, self::ALICE, ['service_id' => $id, 'plan' => 'pro'])));

        $this->pay($orderId);
        $this->work();
        self::assertSame(['succeeded', null], $this->job($orderId));
        $list = $this->services->listFor(self::ALICE);
        self::assertSame([1, 'Business', '2027-12-01'], [count($list), $list[0]['plan'], $list[0]['paid_until']?->format('Y-m-d')]);
        self::assertSame([['package' => 'paxofi_business']], self::rows('SELECT package FROM hosting_simulated_accounts'));
        self::assertSame('done', $this->change($id)['state']);
        self::assertStringContainsString('Change of hosting plan: Business', json_encode(self::rows('SELECT description FROM invoice_lines'), JSON_THROW_ON_ERROR));

        [$none, $pay, $credit] = $this->move($id, 'starter');
        self::assertSame([null, 0, 2_178_082 + 163_356], [$none, $pay, $credit]);
        self::assertSame('applying', $this->change($id)['state']);
        self::assertSame([], self::rows('SELECT id FROM refunds'), 'no credit before the server has the smaller plan');
        self::assertSame(2, $this->changePlans());
        self::assertSame(['done', 'Starter'], [$this->change($id)['state'], $this->services->listFor(self::ALICE)[0]['plan']]);
        self::assertEquals([['amount_minor' => 2_341_438, 'state' => 'completed', 'destination' => 'credit', 'requested_via' => 'plan_change']], self::rows('SELECT amount_minor, state, destination, requested_via FROM refunds'));
        self::assertEquals([['net_minor' => 2_178_082, 'tax_minor' => 163_356]], self::rows('SELECT net_minor, tax_minor FROM credit_notes'));
        $latest = $this->store->latest($id);
        self::assertNotNull($latest);
        self::assertSame(['amount' => 2_341_438, 'waiting' => false], $this->store->creditOf($latest->id));
        self::assertSame([], $this->store->credits($latest->id));

        // The same refund ID again books nothing.
        $again = self::rows('SELECT id, invoice_id FROM refunds')[0];
        self::assertIsString($again['id']);
        self::assertIsString($again['invoice_id']);
        self::assertSame(RefundState::Completed, $this->refunds->creditPlanChange($again['id'], $again['invoice_id'], 2_341_438, $this->clock->now())->state);
        self::assertCount(1, self::rows('SELECT id FROM credit_notes'));
        // Up again costs the same: the paid-back line gives nothing twice.
        self::assertSame(2_341_438, $this->move($id, 'business')[1]);
    }

    /** H-24: what the account uses must fit; H-26: a large credit waits for a second person. */
    public function testASmallerPlanMustFitAndALargeCreditWaitsForStaff(): void
    {
        $id = $this->hosted('simulate-verified-big.com');
        $order = $this->move($id, 'pro')[0];
        self::assertIsString($order);
        $this->pay($order);
        $this->work();
        self::assertSame('Pro', $this->services->listFor(self::ALICE)[0]['plan']);

        self::pdo()->exec("UPDATE hosting_simulated_accounts SET domain = 'simulate-full-big.com'");
        $this->clock->advance('+1 second');
        $this->changes->ask(self::ALICE_ID, self::ALICE, ['service_id' => $id, 'plan' => 'starter']);
        self::assertSame('checking', $this->change($id)['state']);
        $this->changePlans();
        self::assertSame(['refused', 'over_disk'], [$this->change($id)['state'], $this->change($id)['code']]);
        self::pdo()->exec("UPDATE hosting_simulated_accounts SET domain = 'simulate-verified-big.com'");

        $credit = $this->move($id, 'starter')[2];
        self::assertSame(88_000_000 + 6_600_000, $credit);
        $this->writes = false;
        self::assertSame(1, $this->changePlans());
        self::assertSame(['Pro', 'applying'], [$this->services->listFor(self::ALICE)[0]['plan'], $this->change($id)['state']], 'switched off: it waits');
        self::assertSame(['plan' => 'Starter', 'state' => 'applying', 'code' => 'hosting_writes_off'], $this->services->search('simulate', 10)[0]['change']);
        $this->writes = true;
        $this->days(1);
        self::assertSame(2, $this->changePlans());
        $latest = $this->store->latest($id);
        self::assertNotNull($latest);
        self::assertSame(['amount' => $credit, 'waiting' => true], $this->store->creditOf($latest->id));
        self::assertSame([], self::rows('SELECT id FROM credit_notes'));
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'bola@example.test', ?, 'Bola', 'active', NOW(6), ?)")
            ->execute([self::STAFF, hash('sha256', 'bola@example.test'), random_bytes(32)]);
        $refund = self::rows('SELECT id FROM refunds')[0]['id'];
        self::assertIsString($refund);
        $this->refunds->approve($refund, self::STAFF, $this->clock->now());
        self::assertSame(['amount' => $credit, 'waiting' => false], $this->store->creditOf($latest->id));
    }

    /** H-23: nobody else, no stale or altered amount, no late term, and an unpaid order that ended makes room. */
    public function testWhatIsRefused(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $ask = fn (string $identity, string $account, mixed $plan): string => self::refusal(fn (): array => $this->changes->ask($identity, $account, ['service_id' => $id, 'plan' => $plan]));
        self::assertSame('service_not_found', self::refusal(fn (): array => $this->changes->options(self::BOB, $id)), 'H-01');
        self::assertSame(
            ['not_permitted', 'plan_change_unavailable', 'plan_change_unavailable', 'malformed_request', 'allowed'],
            [$ask(self::ALICE_ID, self::BOB, 'pro'), $ask(self::ALICE_ID, self::ALICE, 'starter'), $ask(self::ALICE_ID, self::ALICE, 'other'), $ask(self::ALICE_ID, self::ALICE, 5), $ask(self::ALICE_ID, self::ALICE, 'business')],
        );
        $confirm = fn (int $pay, bool $terms = true): string => self::refusal(fn (): array => $this->changes->confirm(self::ALICE_ID, self::ALICE, AuditFixtures::client(), [
            'service_id' => $id, 'change' => $this->change($id)['id'], 'pay' => $pay, 'credit' => 0, 'accept_terms' => $terms,
        ]));
        $before = $confirm(3_225_000);
        $this->changePlans();
        self::assertSame(['plan_change_not_ready', 'price_changed', 'terms_not_accepted'], [$before, $confirm(1), $confirm(3_225_000, false)]);
        $this->clock->advance('+30 minutes');
        self::assertNull($this->change($id)['state'], 'a check is good for 30 minutes');

        $orderId = $this->move($id, 'business')[0];
        self::pdo()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$orderId]);
        self::assertNull($this->change($id)['state']);
        self::assertSame('allowed', $ask(self::ALICE_ID, self::ALICE, 'business'));

        $this->days(360);
        self::assertSame(['term_ending', []], [$this->changes->options(self::ALICE, $id)['problem'], $this->changes->options(self::ALICE, $id)['plans']]);
        self::assertSame('term_ending', $ask(self::ALICE_ID, self::ALICE, 'business'));

        $this->expectException(\PDOException::class);
        self::pdo()->exec("UPDATE hosting_services SET term_price_minor = NULL");
    }
}
