<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\Passkeys;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\Passkeys\PasskeyRejected;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\SoftwareAuthenticator;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** A passkey in place of the authenticator code at step-up (THREAT-MODEL-IDENTITY.md §6.29, T-63). */
final class StaffPasskeyStepUpTest extends TestCase
{
    private StaffPasskeyFixtures $f;
    private string $ada;
    private SoftwareAuthenticator $key;

    protected function setUp(): void
    {
        $this->f = new StaffPasskeyFixtures();
        $this->ada = $this->f->invitations->bootstrap('ada@example.test', 'Ada Lovelace', AuditFixtures::client());
        $this->f->activate($this->f->lastToken());
        $this->f->scannedSecret($this->ada);
        $this->key = new SoftwareAuthenticator(StaffPasskeyFixtures::ORIGIN);
        $this->f->addPasskey($this->ada, $this->key);
        $this->f->audit->events = [];
    }

    public function testAPasskeyGivesATokenThatPassesStepUpOnce(): void
    {
        $token = $this->f->stepUpWith($this->ada, $this->key);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertTrue($this->f->secondFactor->verifyStepUp($this->ada, $token, AuditFixtures::client()));
        self::assertFalse($this->f->secondFactor->verifyStepUp($this->ada, $token, AuditFixtures::client()), 'a token works once');
        self::assertSame([AuditEventType::STAFF_PASSKEY_STEP_UP], $this->f->audit->types());
        self::assertSame($this->ada, $this->f->audit->events[0]->details['subject'] ?? null);
    }

    public function testATokenIsBoundToTheMemberItWasIssuedTo(): void
    {
        $bob = $this->f->invitations->invite($this->ada, 'bob@example.test', 'Bob Smith', StaffRole::Support, AuditFixtures::client());
        $token = $this->f->stepUpWith($this->ada, $this->key);

        self::assertFalse($this->f->secondFactor->verifyStepUp($bob, $token, AuditFixtures::client()));
        // Spent by the wrong member's attempt too: it never works afterwards.
        self::assertFalse($this->f->secondFactor->verifyStepUp($this->ada, $token, AuditFixtures::client()));
    }

    public function testMadeUpTokensAndCeremonyIdsDoNotPass(): void
    {
        $begun = $this->f->stepUp->begin($this->ada, AuditFixtures::client());

        self::assertFalse($this->f->secondFactor->verifyStepUp($this->ada, $begun['ceremony_id'], AuditFixtures::client()));
        self::assertFalse($this->f->secondFactor->verifyStepUp($this->ada, str_repeat('A', 43), AuditFixtures::client()));
    }

    public function testAnotherMembersPasskeyIsRefused(): void
    {
        $bob = $this->f->invitations->invite($this->ada, 'bob@example.test', 'Bob Smith', StaffRole::Support, AuditFixtures::client());
        $this->f->activate($this->f->lastToken());
        $this->f->audit->events = [];

        $this->expectRejected(PasskeyRejected::NOT_OWN, fn () => $this->f->stepUpWith($bob, $this->key));
        self::assertSame([AuditEventType::STAFF_PASSKEY_STEP_UP_FAILED], $this->f->audit->types());
        self::assertSame(['subject' => $bob, 'reason' => 'not_own'], $this->f->audit->events[0]->details);
    }

    public function testACeremonyStartedForOneMemberCannotBeFinishedByAnother(): void
    {
        $bob = $this->f->invitations->invite($this->ada, 'bob@example.test', 'Bob Smith', StaffRole::Support, AuditFixtures::client());
        $this->f->activate($this->f->lastToken());
        $this->f->scannedSecret($bob);
        $begun = $this->f->stepUp->begin($this->ada, AuditFixtures::client());

        $this->expectRejected(PasskeyRejected::CEREMONY, fn () => $this->f->stepUp->finish($bob, $begun['ceremony_id'], $this->key->assert($begun['options'], $this->f->handleOf($this->key)), AuditFixtures::client()));
    }

    public function testACeremonyWorksOnce(): void
    {
        $begun = $this->f->stepUp->begin($this->ada, AuditFixtures::client());
        $assertion = $this->key->assert($begun['options'], $this->f->handleOf($this->key));
        $this->f->stepUp->finish($this->ada, $begun['ceremony_id'], $assertion, AuditFixtures::client());

        $this->expectRejected(PasskeyRejected::CEREMONY, fn () => $this->f->stepUp->finish($this->ada, $begun['ceremony_id'], $assertion, AuditFixtures::client()));
    }

    public function testUserVerificationIsRequired(): void
    {
        $this->key->userVerified = false;

        $this->expectRejected(PasskeyRejected::INVALID, fn () => $this->f->stepUpWith($this->ada, $this->key));
    }

    public function testAnUnknownPasskeyIsRefused(): void
    {
        $this->expectRejected(PasskeyRejected::UNKNOWN_CREDENTIAL, fn () => $this->f->stepUpWith($this->ada, new SoftwareAuthenticator(StaffPasskeyFixtures::ORIGIN)));
    }

    public function testACounterThatGoesBackwardsDisablesThePasskey(): void
    {
        $this->f->stepUpWith($this->ada, $this->key);
        $this->f->stepUpWith($this->ada, $this->key);
        $this->key->signCount = 0;

        $this->expectRejected(PasskeyRejected::COUNTER, fn () => $this->f->stepUpWith($this->ada, $this->key));
        self::assertContains('counter_regression', array_column($this->f->store->passkeys, 'disabled'));
        self::assertContains(AuditEventType::STAFF_PASSKEY_CLONE_SUSPECTED, $this->f->audit->types());
    }

    public function testAttemptsAreLimitedPerMember(): void
    {
        $this->f->limiter->hits['staff:step_up_passkey:' . $this->ada] = 20;

        try {
            $this->f->stepUp->begin($this->ada, AuditFixtures::client());
            self::fail('expected a refusal');
        } catch (PasskeyRejected $e) {
            self::assertSame(PasskeyRejected::THROTTLED, $e->reason);
            self::assertGreaterThan(0, $e->retryAfter);
        }
    }

    public function testADisabledMemberCannotStart(): void
    {
        $this->f->directory->members[$this->ada] = 'disabled';

        $this->expectRejected(PasskeyRejected::CEREMONY, fn () => $this->f->stepUp->begin($this->ada, AuditFixtures::client()));
    }

    public function testAuthenticatorAndRecoveryCodesStillWork(): void
    {
        self::assertTrue($this->f->secondFactor->verifyStepUp($this->ada, $this->f->totpCode($this->ada), AuditFixtures::client()));
    }

    private function expectRejected(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('expected ' . $reason);
        } catch (PasskeyRejected $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
