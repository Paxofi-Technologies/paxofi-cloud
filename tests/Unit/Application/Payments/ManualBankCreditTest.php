<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Payments\ManualCredits\ManualBankCredits;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryManualCreditStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Manual bank credit (THREAT-MODEL-PAYMENTS.md §22, PT-112 to PT-121); the ledger and locks are tested on MySQL. */
final class ManualBankCreditTest extends TestCase
{
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b1000000000000000000000000000002';
    private const string FINANCE = 'b3000000000000000000000000000003';
    private const string SUPPORT = 'b2000000000000000000000000000002';
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOLLARS = 'a1000000000000000000000000000002';
    private const string CODE = '123456';

    private InMemoryManualCreditStore $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private FixedSwitchReader $switches;
    private \DateTimeImmutable $now;
    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryManualCreditStore();
        $this->store->naira = [self::ACCOUNT];
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->switches = new FixedSwitchReader(OperatingSwitch::ManualBankCredit);
        $this->now = new \DateTimeImmutable('2027-01-01T10:00:00Z');
    }

    private function desk(): ManualBankCredits
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::BOLA, 'active', StaffRole::Billing);
        $directory->add(self::CHIKA, 'active', StaffRole::Billing);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->profiles = [
            self::BOLA => ['email' => 'bola@example.test', 'full_name' => 'Bola'],
            self::CHIKA => ['email' => 'chika@example.test', 'full_name' => 'Chika'],
            self::FINANCE => ['email' => 'femi@example.test', 'full_name' => 'Femi'],
        ];
        $trail = AuditFixtures::trail($this->audit);

        return new ManualBankCredits(
            new StaffAuthorizer($directory, $trail),
            $this->store,
            $this->switches,
            new ScriptedRateLimiter(),
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codes[] = $code;

                return $code === self::CODE;
            },
            new FixedClock($this->now),
            $trail,
            $directory,
            $this->outbox,
            new RecordingLogger(),
        );
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function asked(array $change = []): array
    {
        return array_merge([
            'account_id' => self::ACCOUNT,
            'amount_minor' => 2_500_000,
            'received_on' => '2026-12-30',
            'reference' => ' ft2636 4a1b ',
            'sender_name' => 'ADA OBI STORES',
            'receiving_last4' => '4821',
            'note' => 'Customer paid into our GTBank account for renewals.',
            'code' => self::CODE,
        ], $change);
    }

    /** @return array<string, mixed> */
    private static function approval(string $id, string $stage = 'credit'): array
    {
        $input = ['id' => $id, 'stage' => $stage, 'note' => 'Seen on the GTBank statement.', 'code' => self::CODE];

        return $stage === 'credit' ? $input + ['statement_checked' => true] : $input;
    }

    private static function client(): ClientContext
    {
        return ClientContext::ip('198.51.100.7');
    }

    private function refusal(\Closure $action): string
    {
        try {
            $action();
        } catch (ManualCreditRefused $e) {
            return $e->reason;
        }
        self::fail('The action was not refused.');
    }

    public function testOneMemberAsksAndAnotherAddsTheCredit(): void
    {
        $desk = $this->desk();
        $asked = $desk->request(self::FINANCE, self::client(), self::asked());
        self::assertSame('PXM-2027-000001', $asked['number']);
        self::assertSame('FT26364A1B', $this->store->rows[$asked['id']]['credit']->bankReference);
        self::assertSame(0, $this->store->balances[self::ACCOUNT] ?? 0);

        self::assertSame('credited', $desk->approve(self::BOLA, self::client(), self::approval($asked['id'])));
        self::assertSame(2_500_000, $this->store->balances[self::ACCOUNT]);
        self::assertSame([AuditEventType::PAYMENT_MANUAL_CREDIT_REQUESTED, AuditEventType::PAYMENT_MANUAL_CREDIT_APPROVED], $this->audit->types());

        $owner = array_values(array_filter($this->outbox->queued, static fn (array $m): bool => $m['template'] === EmailTemplates::MANUAL_CREDIT));
        self::assertCount(1, $owner);
        self::assertSame(['name' => 'Ada Obi', 'event' => 'added', 'number' => 'PXM-2027-000001', 'amount_minor' => '2500000', 'currency' => 'NGN', 'received_on' => '2026-12-30'], $owner[0]['parameters']);

        // MC-10, MC-11, PT-121: nothing the asker typed leaves the row.
        $staff = array_filter($this->outbox->queued, static fn (array $m): bool => $m['template'] === EmailTemplates::BILLING_MANUAL_CREDIT);
        self::assertNotEmpty($staff);
        $said = json_encode([array_column($this->outbox->queued, 'parameters'), array_map(static fn ($e): array => $e->details, $this->audit->events)], \JSON_THROW_ON_ERROR);
        foreach (['FT26364A1B', 'ADA OBI STORES', 'GTBank', '4821'] as $secret) {
            self::assertStringNotContainsString($secret, $said);
        }
    }

    /** MC-2, PT-112: never the same member for both halves, and approval needs its own right. */
    public function testTheAskerCannotApproveAndOnlyApproversCan(): void
    {
        $desk = $this->desk();
        $id = $desk->request(self::BOLA, self::client(), self::asked())['id'];
        self::assertSame(ManualCreditRefused::OWN_REQUEST, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), self::approval($id))));
        self::assertSame(ManualCreditRefused::OWN_REQUEST, $this->refusal(fn () => $desk->reject(self::BOLA, self::client(), ['id' => $id, 'stage' => 'credit', 'note' => 'No.', 'code' => self::CODE])));

        $this->expectException(StaffPermissionDenied::class);
        $desk->approve(self::FINANCE, self::client(), self::approval($id));
    }

    public function testSupportCannotSeeOrAsk(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->desk()->list(self::SUPPORT, self::client());
    }

    /** MC-3, PT-113: the approver says they found it in our own statement; a malformed decision spends no code. */
    public function testApprovalNeedsTheStatementTick(): void
    {
        $desk = $this->desk();
        $id = $desk->request(self::FINANCE, self::client(), self::asked())['id'];
        $this->codes = [];
        foreach ([false, 'yes', null] as $tick) {
            $input = self::approval($id);
            if ($tick === null) {
                unset($input['statement_checked']);
            } else {
                $input['statement_checked'] = $tick;
            }
            self::assertSame(ManualCreditRefused::INVALID, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), $input)));
        }
        self::assertSame([], $this->codes);
        self::assertSame('pending_approval', $this->store->rows[$id]['state']);
    }

    /** PT-116: a fresh code for each step, checked after the shape. */
    public function testAWrongCodeStopsEveryStep(): void
    {
        $desk = $this->desk();
        self::assertSame(ManualCreditRefused::STEP_UP, $this->refusal(fn () => $desk->request(self::FINANCE, self::client(), self::asked(['code' => '000000']))));
        self::assertSame([], $this->store->rows);
        $id = $desk->request(self::FINANCE, self::client(), self::asked())['id'];
        self::assertSame(ManualCreditRefused::STEP_UP, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), ['code' => '000000'] + self::approval($id))));
        self::assertSame('pending_approval', $this->store->rows[$id]['state']);
        $this->codes = [];
        self::assertSame(ManualCreditRefused::INVALID, $this->refusal(fn () => $desk->request(self::FINANCE, self::client(), self::asked(['extra' => 1]))));
        self::assertSame([], $this->codes);
    }

    /** MC-1, MC-4: what may be recorded. */
    public function testWhatCanBeRecorded(): void
    {
        $desk = $this->desk();
        $bad = [
            ['amount_minor' => 9_999],
            ['amount_minor' => 500_000_001],
            ['amount_minor' => '2500000'],
            ['received_on' => '2027-01-02'],
            ['received_on' => '2026-10-01'],
            ['received_on' => '2026-02-30'],
            ['reference' => 'ab'],
            ['reference' => 'FT<script>'],
            ['sender_name' => 'A'],
            ['receiving_last4' => '482'],
            ['note' => ''],
            ['account_id' => 'not-an-id'],
        ];
        foreach ($bad as $change) {
            self::assertSame(ManualCreditRefused::INVALID, $this->refusal(fn () => $desk->request(self::FINANCE, self::client(), self::asked($change))), (string) json_encode($change));
        }
        self::assertSame(ManualCreditRefused::NOT_NAIRA, $this->refusal(fn () => $desk->request(self::FINANCE, self::client(), self::asked(['account_id' => self::DOLLARS]))));
        self::assertSame([], $this->store->rows);
        // Ninety days back is still allowed.
        $desk->request(self::FINANCE, self::client(), self::asked(['received_on' => '2026-10-03']));
    }

    /** Bank dates are Nigerian: at 23:30 UTC on 31 December it is already 1 January in Lagos. */
    public function testTodayIsTodayInLagos(): void
    {
        $at = new \DateTimeImmutable('2026-12-31T23:30:00Z');
        self::assertNotNull(ManualBankCredits::receivedOn('2027-01-01', $at));
        self::assertNull(ManualBankCredits::receivedOn('2027-01-02', $at));
    }

    /** MC-5, PT-114: one bank payment, one credit; a rejected request frees its reference. */
    public function testTheSameBankReferenceIsCreditedOnce(): void
    {
        $desk = $this->desk();
        $first = $desk->request(self::FINANCE, self::client(), self::asked())['id'];
        self::assertSame(ManualCreditRefused::REFERENCE_USED, $this->refusal(fn () => $desk->request(self::CHIKA, self::client(), self::asked(['reference' => 'FT26364A1B']))));
        self::assertSame('rejected', $desk->reject(self::BOLA, self::client(), ['id' => $first, 'stage' => 'credit', 'note' => 'Not on our statement.', 'code' => self::CODE]));
        $desk->request(self::CHIKA, self::client(), self::asked());
        self::assertCount(2, $this->store->rows);
    }

    /** MC-9, PT-108: off stops new requests and approvals, never a reversal. */
    public function testTheSwitch(): void
    {
        $desk = $this->desk();
        $id = $desk->request(self::FINANCE, self::client(), self::asked())['id'];
        $credited = $desk->request(self::FINANCE, self::client(), self::asked(['reference' => 'FT999999']))['id'];
        $desk->approve(self::BOLA, self::client(), self::approval($credited));

        $this->switches->on = [];
        self::assertFalse($desk->list(self::FINANCE, self::client())['enabled']);
        self::assertSame(ManualCreditRefused::OFF, $this->refusal(fn () => $desk->request(self::FINANCE, self::client(), self::asked(['reference' => 'FT777777']))));
        self::assertSame(ManualCreditRefused::OFF, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), self::approval($id))));
        self::assertSame('cancelled', $desk->cancel(self::FINANCE, self::client(), ['id' => $id, 'stage' => 'credit', 'code' => self::CODE]));

        $desk->reverse(self::FINANCE, self::client(), ['id' => $credited, 'reason' => 'recorded_in_error', 'note' => 'Wrong account.', 'code' => self::CODE]);
        self::assertSame('reversed', $desk->approve(self::CHIKA, self::client(), self::approval($credited, 'reversal')));
        self::assertSame(0, $this->store->balances[self::ACCOUNT]);
    }

    /** MC-7, MC-8, PT-118, PT-119: two people to take it back, bound to the stage, never more than is unspent. */
    public function testTakingACreditBack(): void
    {
        $desk = $this->desk();
        $id = $desk->request(self::FINANCE, self::client(), self::asked())['id'];
        // A decision for a stage that is not waiting decides nothing.
        self::assertSame(ManualCreditRefused::WRONG_STAGE, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), self::approval($id, 'reversal'))));
        $desk->approve(self::BOLA, self::client(), self::approval($id));
        self::assertSame(ManualCreditRefused::WRONG_STAGE, $this->refusal(fn () => $desk->approve(self::CHIKA, self::client(), self::approval($id))));

        $reverse = ['id' => $id, 'reason' => 'bank_recalled', 'note' => 'The bank recalled it.', 'code' => self::CODE];
        self::assertSame(ManualCreditRefused::INVALID, $this->refusal(fn () => $desk->reverse(self::FINANCE, self::client(), ['reason' => 'changed_mind'] + $reverse)));
        $desk->reverse(self::CHIKA, self::client(), $reverse);
        self::assertSame(ManualCreditRefused::OWN_REQUEST, $this->refusal(fn () => $desk->approve(self::CHIKA, self::client(), self::approval($id, 'reversal'))));
        self::assertSame(ManualCreditRefused::NOT_YOURS, $this->refusal(fn () => $desk->cancel(self::BOLA, self::client(), ['id' => $id, 'stage' => 'reversal', 'code' => self::CODE])));
        self::assertSame('credited', $desk->reject(self::BOLA, self::client(), ['id' => $id, 'stage' => 'reversal', 'note' => 'The recall failed.', 'code' => self::CODE]));

        $desk->reverse(self::CHIKA, self::client(), $reverse);
        $this->store->balances[self::ACCOUNT] = 1_000_000;
        self::assertSame(ManualCreditRefused::NOT_ENOUGH_CREDIT, $this->refusal(fn () => $desk->approve(self::BOLA, self::client(), self::approval($id, 'reversal'))));
        self::assertSame('credited', $desk->cancel(self::CHIKA, self::client(), ['id' => $id, 'stage' => 'reversal', 'code' => self::CODE]));

        $desk->reverse(self::CHIKA, self::client(), $reverse);
        $this->store->balances[self::ACCOUNT] = 2_500_000;
        self::assertSame('reversed', $desk->approve(self::BOLA, self::client(), self::approval($id, 'reversal')));
        $owner = array_values(array_filter($this->outbox->queued, static fn (array $m): bool => $m['template'] === EmailTemplates::MANUAL_CREDIT));
        self::assertSame(['added', 'taken_back'], array_map(static fn (array $m): string => $m['parameters']['event'], $owner));
        self::assertContains(AuditEventType::PAYMENT_MANUAL_CREDIT_REVERSED, $this->audit->types());
        self::assertContains(AuditEventType::PAYMENT_MANUAL_CREDIT_REFUSED, $this->audit->types());
    }

    /** MC-12: the queue for approval has a ceiling. */
    public function testNoMoreThanTenWait(): void
    {
        $desk = $this->desk();
        for ($i = 0; $i < 10; ++$i) {
            $desk->request(self::FINANCE, self::client(), self::asked(['reference' => 'REF' . (1000 + $i)]));
        }
        self::assertSame(ManualCreditRefused::TOO_MANY_WAITING, $this->refusal(fn () => $desk->request(self::CHIKA, self::client(), self::asked(['reference' => 'REF9999']))));
    }

    /** The list shows whose stage it is, never a staff ID. */
    public function testTheListMarksTheReadersOwnRequests(): void
    {
        $desk = $this->desk();
        $desk->request(self::FINANCE, self::client(), self::asked());
        $mine = $desk->list(self::FINANCE, self::client());
        $theirs = $desk->list(self::BOLA, self::client());
        self::assertTrue($mine['enabled']);
        self::assertTrue($mine['credits'][0]['mine']);
        self::assertFalse($theirs['credits'][0]['mine']);
        self::assertArrayNotHasKey('requested_by', $theirs['credits'][0]);
        self::assertArrayNotHasKey('reversal_requested_by', $theirs['credits'][0]);
    }
}
