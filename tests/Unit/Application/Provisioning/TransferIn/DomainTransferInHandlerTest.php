<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferInHandler;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInLine;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FakeTransferCodes;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainTransfersIn;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\ScriptedTransferrer;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.32: PV-262, PV-265 to PV-267, PV-271; PV-T128 to PV-T131. */
final class DomainTransferInHandlerTest extends TestCase
{
    private const string CODE = 'Xy9#mK2$pQ';

    private InMemoryDomainTransfersIn $store;
    private ScriptedTransferrer $registrar;
    private FakeTransferCodes $codes;
    private InMemoryDomainCostStore $costs;
    private InMemoryFxRateStore $rates;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20T12:00:00Z'));
        $this->store = new InMemoryDomainTransfersIn();
        $this->registrar = new ScriptedTransferrer('domainnameapi');
        $this->codes = new FakeTransferCodes();
        $this->costs = new InMemoryDomainCostStore();
        $this->rates = new InMemoryFxRateStore();
        $this->audit = new InMemoryAuditLog();
        $this->rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-19T00:00:00Z'));
        // Transfer cost $10.00 = ₦15,000 against a price paid of ₦18,000.
        $this->cost(1000);
        $this->store->add($this->line());
    }

    private function cost(?int $transferUsdCents): void
    {
        $this->costs->saveSnapshot('domainnameapi', new TldCostList([new TldCost(
            new TldName('com'),
            CostAmount::ofMinor(CostCurrency::USD, 900),
            CostAmount::ofMinor(CostCurrency::USD, 1000),
            $transferUsdCents === null ? null : CostAmount::ofMinor(CostCurrency::USD, $transferUsdCents),
            null,
            1,
            10,
            'active',
        )], [], 'live'), null, new \DateTimeImmutable('2026-12-19T02:00:00Z'));
    }

    private function line(string $domain = 'alice-shop.com', ?string $sealed = 'default', ?\DateTimeImmutable $sentAt = null, bool $recorded = false, int $years = 1, string $phone = '+2348012345678'): TransferInLine
    {
        return new TransferInLine(
            new RegistrationLine('o1', 1, 'acct1', $domain, $years, 1_800_000, Currency::NGN, 'domainnameapi', 'Alice Ade', null, '1 Test Street', null, 'Ikeja', 'Lagos', '100001', 'NG', $phone, 'alice@example.com', WhoisPrivacy::Public),
            $sealed === 'default' ? $this->codes->seal($domain, self::CODE) : $sealed,
            $sentAt,
            $recorded,
        );
    }

    private static function job(bool $uncertain = false, bool $approved = false): ClaimedJob
    {
        return new ClaimedJob('job1', 'o1', 1, JobKind::DomainTransferIn, $uncertain ? 2 : 1, $uncertain, str_repeat('a', 32), lossApproved: $approved);
    }

    private function handler(): DomainTransferInHandler
    {
        return new DomainTransferInHandler($this->store, [$this->registrar], $this->codes, $this->costs, ['domainnameapi' => 'live'], $this->rates, AuditFixtures::trail($this->audit), $this->clock);
    }

    private function line1(): TransferInLine
    {
        return $this->store->line('o1', 1) ?? throw new \LogicException('no line');
    }

    /** @return list<string> */
    private function auditTypes(): array
    {
        return array_map(static fn ($e): string => $e->type, $this->audit->events);
    }

    public function testAnAcceptedTransferIsMarkedSentAndTheJobWaitsSixHours(): void
    {
        $outcome = $this->handler()->run(self::job());

        self::assertSame(JobOutcome::WAITING, $outcome->result);
        self::assertSame('transfer_pending', $outcome->code);
        self::assertSame(21600, $outcome->deferSeconds);
        self::assertFalse($outcome->uncertain);
        self::assertCount(1, $this->registrar->sent);
        $request = $this->registrar->sent[0];
        self::assertSame('alice-shop.com', $request->domain);
        self::assertSame(self::CODE, $request->authCode());
        self::assertSame(1, $request->years);
        self::assertSame(WhoisPrivacy::Public, $request->privacy, 'PV-264: the privacy the customer ordered is carried');
        self::assertSame('2348012345678', $request->registrant->phoneCountryCode . $request->registrant->phoneNumber);
        self::assertEquals($this->clock->now(), $this->line1()->sentAt);
        self::assertSame([AuditEventType::DOMAIN_TRANSFER_IN_SENT], $this->auditTypes());
    }

    public function testTheCodeIsNeverInAuditDetailsOrTheRequestDump(): void
    {
        $this->handler()->run(self::job());

        $dump = print_r($this->registrar->sent[0], true);
        self::assertStringNotContainsString(self::CODE, $dump, 'PV-T128: a dump of the request hides the code');
        self::assertStringNotContainsString(self::CODE, json_encode(array_map(static fn ($e) => $e->details, $this->audit->events), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('alice-shop.com', json_encode(array_map(static fn ($e) => $e->details, $this->audit->events), JSON_THROW_ON_ERROR), 'PV-271: no name in audit details');
    }

    public function testAWaitingTransferCompletesAndIsRecordedWithTheRegistrarsExpiry(): void
    {
        $this->store->add($this->line(sealed: 'default', sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::completed(new \DateTimeImmutable('2028-02-01T00:00:00Z'))];

        $outcome = $this->handler()->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame([], $this->registrar->sent, 'never sent again');
        self::assertCount(1, $this->store->recorded);
        $domain = $this->store->recorded[0];
        self::assertSame(['acct1', 'o1', 1, 'alice-shop.com', 'domainnameapi', false], [$domain->accountId, $domain->orderId, $domain->lineNo, $domain->name, $domain->registrar, $domain->simulated]);
        self::assertEquals($this->clock->now(), $domain->transferredAt, 'PV-267: the DM-10 60-day period starts at completion');
        self::assertEquals(new \DateTimeImmutable('2028-02-01T00:00:00Z'), $domain->expiresAt);
        self::assertNull($this->line1()->sealedAuthCode, 'PV-262: purged once complete');
        self::assertSame(AuditEventType::DOMAIN_TRANSFER_IN_COMPLETED, $this->audit->events[0]->type);
        self::assertSame($domain->id, $this->audit->events[0]->details['domain_id']);
    }

    public function testAPendingTransferWaitsAgainUntilSevenDaysThenGoesToStaff(): void
    {
        $sent = new \DateTimeImmutable('2026-12-20T12:00:00Z');
        $this->store->add($this->line(sentAt: $sent));
        $this->registrar->statusAnswers = [TransferInStatus::pending(), TransferInStatus::pending()];

        self::assertSame(JobOutcome::WAITING, $this->handler()->run(self::job())->result);

        $this->clock->setTo($sent->modify('+7 days'));
        $outcome = $this->handler()->run(self::job());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'transfer_timeout'], [$outcome->result, $outcome->code]);
        self::assertNull($this->line1()->sealedAuthCode, 'PV-262: purged after a timeout');
        self::assertSame(AuditEventType::DOMAIN_TRANSFER_IN_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testARejectedTransferFailsOnceSoItIsRefunded(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::rejected()];

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::FAILED, 'transfer_rejected'], [$outcome->result, $outcome->code]);
        self::assertFalse($outcome->uncertain);
        self::assertNull($this->line1()->sealedAuthCode);
        self::assertSame([], $this->store->recorded);
        self::assertSame(AuditEventType::DOMAIN_TRANSFER_IN_REJECTED, $this->audit->events[0]->type);
    }

    public function testAnUnreadableStatusAfterSendingIsUncertainSoItCanNeverBeRefundedByExhaustion(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::problem(JobOutcome::retry('registrar_error')), TransferInStatus::problem(JobOutcome::failed('registrar_refused'))];

        $first = $this->handler()->run(self::job());
        self::assertSame([JobOutcome::RETRY, true], [$first->result, $first->uncertain]);
        $second = $this->handler()->run(self::job());
        self::assertSame(JobOutcome::NEEDS_STAFF, $second->result, 'a sent transfer is never failed by a status read');
    }

    public function testATransferTheRegistrarLostGoesToStaff(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::notFound()];

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'transfer_lost'], [$outcome->result, $outcome->code]);
    }

    /** PV-301, PV-T145. */
    public function testPrivacyIsSetBeforeTheDomainIsRecordedWhenTheTransferCouldNotCarryIt(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::completed(new \DateTimeImmutable('2028-02-01T00:00:00Z'))];
        $this->registrar->privacyAnswers = [JobOutcome::succeeded()];

        $outcome = $this->handler()->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame([['alice-shop.com', WhoisPrivacy::Public]], $this->registrar->privacyCalls, 'the privacy the customer ordered');
        self::assertCount(1, $this->store->recorded);
    }

    public function testAPrivacyRetryIsUncertainSoTheDomainIsNeverRefundedAndNothingIsRecorded(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::completed(new \DateTimeImmutable('2028-02-01T00:00:00Z'))];
        $this->registrar->privacyAnswers = [JobOutcome::retry('transport')];

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::RETRY, 'privacy_pending', true], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertSame([], $this->store->recorded);
    }

    public function testAPrivacyRefusalGoesToStaffAndADeferralWaits(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $completed = TransferInStatus::completed(new \DateTimeImmutable('2028-02-01T00:00:00Z'));
        $this->registrar->statusAnswers = [$completed, $completed];
        $this->registrar->privacyAnswers = [JobOutcome::needsStaff('privacy_refused'), JobOutcome::deferred('circuit_open', 60)];

        $staff = $this->handler()->run(self::job());
        $deferred = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_not_applied'], [$staff->result, $staff->code]);
        self::assertSame(AuditEventType::DOMAIN_TRANSFER_IN_NEEDS_STAFF, $this->audit->events[0]->type);
        self::assertSame([JobOutcome::DEFERRED, 'circuit_open'], [$deferred->result, $deferred->code]);
        self::assertSame([], $this->store->recorded);
    }

    public function testACompletedStatusWithoutAReadableExpiryIsNotRecorded(): void
    {
        $this->store->add($this->line(sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z')));
        $this->registrar->statusAnswers = [TransferInStatus::completed(null), TransferInStatus::completed(new \DateTimeImmutable('2026-01-01T00:00:00Z'))];

        foreach ([1, 2] as $_) {
            $outcome = $this->handler()->run(self::job());
            self::assertSame([JobOutcome::RETRY, 'transfer_expiry_unknown', true], [$outcome->result, $outcome->code, $outcome->uncertain]);
        }
        self::assertSame([], $this->store->recorded);
    }

    public function testAnUncertainJobOnlyReadsTheStatusAndNeverSendsTwice(): void
    {
        $this->registrar->statusAnswers = [TransferInStatus::notFound(), TransferInStatus::pending()];

        $first = $this->handler()->run(self::job(uncertain: true));
        self::assertSame([JobOutcome::RETRY, 'transfer_unconfirmed', true], [$first->result, $first->code, $first->uncertain]);
        self::assertNull($this->line1()->sentAt);

        $second = $this->handler()->run(self::job(uncertain: true));
        self::assertSame(JobOutcome::WAITING, $second->result, 'PV-266: once the registrar shows it, the job waits and is no longer uncertain');
        self::assertNotNull($this->line1()->sentAt);
        self::assertSame([], $this->registrar->sent);
    }

    public function testARefusalBeforeTheTransferStartsFailsAndPurgesTheCode(): void
    {
        $this->registrar->transferAnswers = [JobOutcome::failed('registrar_refused')];

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::FAILED, 'registrar_refused'], [$outcome->result, $outcome->code]);
        self::assertNull($this->line1()->sentAt);
        self::assertNull($this->line1()->sealedAuthCode);
    }

    public function testATimeoutWhileSendingIsUncertainAndKeepsTheCode(): void
    {
        $this->registrar->transferAnswers = [JobOutcome::retryUncertain('transport')];

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::RETRY, true], [$outcome->result, $outcome->uncertain]);
        self::assertNotNull($this->line1()->sealedAuthCode);
        self::assertNull($this->line1()->sentAt);
    }

    public function testACodeSealedForAnotherDomainIsRefusedAndNothingIsSent(): void
    {
        $this->store->add($this->line(sealed: $this->codes->seal('someone-else.com', self::CODE)));

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'auth_code_invalid'], [$outcome->result, $outcome->code], 'PV-T129');
        self::assertSame([], $this->registrar->sent);
        self::assertNull($this->line1()->sealedAuthCode);
    }

    public function testAPurgedCodeWaitsForStaff(): void
    {
        $this->store->add($this->line(sealed: null));

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'auth_code_missing'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->registrar->sent);
    }

    public function testTheLossGuardUsesTheTransferCostAndAnApprovalSkipsIt(): void
    {
        // $13.00 = ₦19,500 against ₦18,000 paid.
        $this->cost(1300);
        $held = $this->handler()->run(self::job());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'loss_hold'], [$held->result, $held->code]);
        self::assertSame([], $this->registrar->sent);
        self::assertSame(AuditEventType::PROVISIONING_LOSS_HOLD, $this->audit->events[0]->type);

        self::assertSame(JobOutcome::WAITING, $this->handler()->run(self::job(approved: true))->result);
    }

    public function testNoTransferCostWaitsForStaff(): void
    {
        $this->cost(null);

        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'cost_unknown'], [$outcome->result, $outcome->code]);
    }

    public function testLinesThatCannotBeSentWaitForStaff(): void
    {
        $this->store->lines = [];
        self::assertSame('line_missing', $this->handler()->run(self::job())->code);

        $this->store->add($this->line(years: 2));
        self::assertSame('period_unsupported', $this->handler()->run(self::job())->code);

        $this->store->add($this->line(phone: 'not a phone'));
        self::assertSame('registrant_invalid', $this->handler()->run(self::job())->code);

        $this->store->add($this->line());
        $other = new DomainTransferInHandler($this->store, [new ScriptedTransferrer('namecheap')], $this->codes, $this->costs, [], $this->rates, AuditFixtures::trail($this->audit), $this->clock);
        self::assertSame('registrar_unsupported', $other->run(self::job())->code);
        self::assertSame([], $this->registrar->sent);
    }

    public function testAnAlreadyRecordedTransferSucceedsWithoutACall(): void
    {
        $this->store->add($this->line(sealed: null, sentAt: new \DateTimeImmutable('2026-12-19T12:00:00Z'), recorded: true));

        self::assertSame(JobOutcome::SUCCEEDED, $this->handler()->run(self::job())->result);
        self::assertSame([], $this->registrar->statusReads);
    }
}
