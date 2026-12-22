<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\TransferOut;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockState;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOutRefused;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainLocks;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** A customer locks, unlocks and asks for a transfer code (THREAT-MODEL-PROVISIONING.md PV-273 to PV-276, PV-279; PV-T134, PV-T139). */
final class DomainTransferOutTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string OWNER = 'd1000000000000000000000000000002';

    private InMemoryDomainLocks $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private DomainTransferOut $service;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainLocks();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->store->owners[self::ACCOUNT] = self::OWNER;
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $identities = new InMemoryIdentityStore();
        foreach ([self::ME => 'me@example.ng', self::OWNER => 'owner@example.ng'] as $id => $email) {
            $identities->identities[$id] = [
                'id' => $id, 'email' => $email, 'lookup' => (new EmailAddress($email))->hash(), 'full_name' => 'Ada Okafor',
                'phone' => '+2348012345678', 'password_hash' => 'x', 'status' => 'active', 'terms' => '2026-10-01', 'verified_at' => null, 'account_id' => self::ACCOUNT,
            ];
        }
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-19T09:00:00Z'));
        $this->service = new DomainTransferOut($this->store, $this->clock, AuditFixtures::trail($this->audit), DomainTransferOut::availableIn('staging'), AuditFixtures::alerts($identities, $this->outbox));
    }

    /** @param list<string> $available */
    private function service(array $available): DomainTransferOut
    {
        return new DomainTransferOut($this->store, $this->clock, AuditFixtures::trail($this->audit), $available);
    }

    private function refusal(callable $call): DomainTransferOutRefused
    {
        try {
            $call();
        } catch (DomainTransferOutRefused $e) {
            return $e;
        }
        self::fail('The request was accepted.');
    }

    private function client(): ClientContext
    {
        return ClientContext::ip('203.0.113.9');
    }

    public function testProductionOffersNothingUntilTheCallsShip(): void
    {
        self::assertSame([], DomainTransferOut::availableIn('production'));
        self::assertContains('domainnameapi:simulated', DomainTransferOut::availableIn('staging'));
        $view = $this->service(DomainTransferOut::availableIn('production'))->view(self::ACCOUNT, self::DOMAIN);
        self::assertFalse($view?->available);
        $e = $this->refusal(fn () => $this->service([])->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]));
        self::assertSame(DomainTransferOutRefused::UNAVAILABLE, $e->reason);
    }

    public function testAnUnlockIsQueuedAuditedAndAnnouncedToTheMemberAndTheOwner(): void
    {
        $view = $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]);

        self::assertSame(LockRequest::UNLOCK, $view->state->openLockKind);
        self::assertSame(DomainLockState::UNKNOWN, $view->state->lock);
        self::assertSame([AuditEventType::DOMAIN_LOCK_REQUESTED], $this->audit->types());
        self::assertSame('unlock', $this->audit->events[0]->details['kind'] ?? null);
        self::assertSame(['me@example.ng', 'owner@example.ng'], array_column($this->outbox->queued, 'to'));
        foreach ($this->outbox->queued as $email) {
            self::assertSame(EmailTemplates::SECURITY_CHANGE, $email['template']);
            self::assertSame(DomainTransferOut::UNLOCK_CHANGE, $email['parameters']['change'] ?? null);
            self::assertStringNotContainsString('example.com', implode(' ', $email['parameters']), 'PV-279: no domain is named');
        }
    }

    public function testTheOwnerIsToldOnceWhenTheyAskThemselvesAndALockSendsNoEmail(): void
    {
        $this->service->requestCode(self::OWNER, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]);
        self::assertSame(['owner@example.ng'], array_column($this->outbox->queued, 'to'));

        $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]);
        self::assertCount(1, $this->outbox->queued);
    }

    public function testUnlockAndCodesWaitFortyEightHoursAfterTheOwnersEmailChangedButALockDoesNot(): void
    {
        $changes = new class () implements \PaxofiCloud\Application\Contracts\RecentEmailChanges {
            /** @var array<string, bool> */
            public array $recent = [];

            public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool
            {
                return $this->recent[$accountId] ?? false;
            }
        };
        $changes->recent[self::ACCOUNT] = true;
        $service = new DomainTransferOut($this->store, $this->clock, AuditFixtures::trail($this->audit), DomainTransferOut::availableIn('staging'), null, $changes);

        $unlock = $this->refusal(fn () => $service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]));
        $code = $this->refusal(fn () => $service->requestCode(self::OWNER, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]));

        self::assertSame([DomainTransferOutRefused::RECENT_EMAIL_CHANGE, DomainTransferOutRefused::RECENT_EMAIL_CHANGE], [$unlock->reason, $code->reason]);
        self::assertSame('recent_email_change', $this->audit->events[0]->details['reason'] ?? null);
        $view = $service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]);
        self::assertSame(LockRequest::LOCK, $view->state->openLockKind, 'locking stays possible: it only protects');

        $changes->recent[self::ACCOUNT] = false;
        $this->store->requests = [];
        $view = $service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]);
        self::assertSame(LockRequest::UNLOCK, $view->state->openLockKind);
    }

    public function testUnlockAndCodesWaitFortyEightHoursAfterASupportRecoveryButALockDoesNot(): void
    {
        $flags = new \PaxofiCloud\Tests\Support\FlagRecentSignInChanges();
        $flags->recovered[self::ACCOUNT] = true;
        $service = new DomainTransferOut($this->store, $this->clock, AuditFixtures::trail($this->audit), DomainTransferOut::availableIn('staging'), null, $flags, $flags);

        $unlock = $this->refusal(fn () => $service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]));
        $code = $this->refusal(fn () => $service->requestCode(self::OWNER, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]));

        self::assertSame([DomainTransferOutRefused::RECENT_RECOVERY, DomainTransferOutRefused::RECENT_RECOVERY], [$unlock->reason, $code->reason], 'PV-345, T-81');
        self::assertSame('recent_sign_in_recovery', $this->audit->events[0]->details['reason'] ?? null);
        $view = $service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]);
        self::assertSame(LockRequest::LOCK, $view->state->openLockKind, 'locking stays possible: it only protects');
    }

    /** PV-306: gone at the registrar, so unlock and codes wait for staff; locking is still allowed. */
    public function testADomainGoneAtTheRegistrarGivesNoUnlockAndNoCode(): void
    {
        $this->store->gone[self::DOMAIN] = true;

        $unlock = $this->refusal(fn () => $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]));
        $code = $this->refusal(fn () => $this->service->requestCode(self::OWNER, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]));

        self::assertSame([DomainTransferOutRefused::CONTACT_SUPPORT, DomainTransferOutRefused::CONTACT_SUPPORT], [$unlock->reason, $code->reason]);
        self::assertSame([AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED, AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED], $this->audit->types());
        self::assertSame([], $this->outbox->queued);
        $view = $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]);
        self::assertSame(LockRequest::LOCK, $view->state->openLockKind);
    }

    /** PV-336: on abuse hold, so no unlock and no code; locking is still allowed. */
    public function testADomainOnAbuseHoldGivesNoUnlockAndNoCode(): void
    {
        $this->store->held[self::DOMAIN] = true;

        $unlock = $this->refusal(fn () => $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]));
        $code = $this->refusal(fn () => $this->service->requestCode(self::OWNER, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]));

        self::assertSame([DomainTransferOutRefused::SUSPENDED, DomainTransferOutRefused::SUSPENDED], [$unlock->reason, $code->reason]);
        self::assertSame([], $this->outbox->queued);
        $view = $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]);
        self::assertSame(LockRequest::LOCK, $view->state->openLockKind);
    }

    public function testAnotherAccountsDomainAndBadInputAreRefused(): void
    {
        self::assertNull($this->service->view(self::OTHER, self::DOMAIN));
        self::assertSame(DomainTransferOutRefused::NOT_FOUND, $this->refusal(fn () => $this->service->setLock(self::ME, self::OTHER, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]))->reason);
        foreach ([[], ['domain_id' => self::DOMAIN], ['domain_id' => self::DOMAIN, 'locked' => 'no'], ['domain_id' => 'x', 'locked' => true], ['domain_id' => self::DOMAIN, 'locked' => true, 'extra' => 1]] as $input) {
            self::assertSame(DomainTransferOutRefused::MALFORMED, $this->refusal(fn () => $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), $input))->reason);
        }
        self::assertSame(DomainTransferOutRefused::MALFORMED, $this->refusal(fn () => $this->service->requestCode(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'to' => 'x@y.z']))->reason);
        self::assertSame([AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED], $this->audit->types());
    }

    public function testOneOpenRequestAndNoChangeToTheStateItHas(): void
    {
        $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]);
        self::assertSame(DomainTransferOutRefused::PENDING, $this->refusal(fn () => $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => true]))->reason);

        foreach (array_keys($this->store->requests) as $id) {
            $this->store->succeed($id, $this->clock->now());
        }
        self::assertSame(DomainLockState::UNLOCKED, $this->service->view(self::ACCOUNT, self::DOMAIN)?->state->lock);
        self::assertSame(DomainTransferOutRefused::UNCHANGED, $this->refusal(fn () => $this->service->setLock(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN, 'locked' => false]))->reason);
        self::assertSame('2026-12-26T09:00:00+00:00', $this->service->view(self::ACCOUNT, self::DOMAIN)?->toArray()['relock_at'], 'PV-280: locked again after 7 days');
    }

    public function testAtMostThreeCodeRequestsADay(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $view = $this->service->requestCode(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]);
            self::assertSame(2 - $i, $view->codeEmailsLeft);
            foreach (array_keys($this->store->requests) as $id) {
                $this->store->succeed($id, $this->clock->now());
            }
            $this->clock->advance('+60 seconds');
        }
        $e = $this->refusal(fn () => $this->service->requestCode(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN]));
        self::assertSame(DomainTransferOutRefused::TOO_MANY, $e->reason);
        self::assertGreaterThan(86000, $e->retryAfter);
    }

    public function testTheViewNeverCarriesACode(): void
    {
        $view = $this->service->requestCode(self::ME, self::ACCOUNT, $this->client(), ['domain_id' => self::DOMAIN])->toArray();
        self::assertTrue($view['code_pending']);
        self::assertSame(['domain_id', 'domain', 'available', 'lock', 'lock_changed_at', 'pending_lock', 'code_pending', 'code_emails_left', 'relock_at', 'transfer_out', 'transfer_started_at'], array_keys($view));
    }
}
