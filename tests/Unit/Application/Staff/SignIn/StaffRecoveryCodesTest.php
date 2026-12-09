<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\SignIn;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\SignIn\StaffRecoveryCodeAlerts;
use PaxofiCloud\Application\Staff\SignIn\StaffRecoveryCodes;
use PaxofiCloud\Application\Staff\SignIn\StaffRecoveryCodesRefused;
use PaxofiCloud\Application\Staff\SignIn\StaffSecondFactor;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\MfaFixtures;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-IDENTITY.md §6.28, T-61, T-62. */
final class StaffRecoveryCodesTest extends TestCase
{
    private const string EMAIL = 'ada@example.test';

    private StaffPasskeyFixtures $f;
    private string $staffId;
    /** @var list<string> */
    private array $codes;
    private StaffSecondFactor $secondFactor;
    private StaffRecoveryCodes $recovery;

    protected function setUp(): void
    {
        $this->f = new StaffPasskeyFixtures();
        $this->staffId = $this->f->invitations->bootstrap(self::EMAIL, 'Ada Lovelace', AuditFixtures::client());
        $this->codes = $this->f->activate($this->f->lastToken());
        $this->f->audit->events = [];
        $this->f->outbox->queued = [];
        $trail = AuditFixtures::trail($this->f->audit);
        $alerts = new StaffRecoveryCodeAlerts($this->f->credentials, $trail, $this->f->outbox, $this->f->clock, $this->f->logger);
        $this->secondFactor = new StaffSecondFactor($this->f->credentials, MfaFixtures::crypto(), $this->f->clock, $alerts);
        $this->recovery = new StaffRecoveryCodes($this->f->credentials, MfaFixtures::crypto(), $this->secondFactor, $this->f->hasher, $this->f->directory, $this->f->limiter, $trail, $alerts);
    }

    public function testStepUpTakesAnAuthenticatorCodeOrOneUnusedRecoveryCode(): void
    {
        self::assertTrue($this->secondFactor->verifyStepUp($this->staffId, $this->f->totpCode($this->staffId), AuditFixtures::client()));
        self::assertSame([], $this->f->audit->types(), 'an authenticator code is not a recovery-code event');

        $typed = strtolower(substr($this->codes[0], 0, 4)) . ' ' . substr($this->codes[0], 4);
        self::assertTrue($this->secondFactor->verifyStepUp($this->staffId, $typed, AuditFixtures::client()), 'case, dashes and spaces do not matter');
        self::assertFalse($this->secondFactor->verifyStepUp($this->staffId, $this->codes[0], AuditFixtures::client()), 'T-61: a recovery code works once');

        self::assertSame([AuditEventType::STAFF_RECOVERY_CODE_USED], $this->f->audit->types());
        self::assertSame(['subject' => $this->staffId, 'via' => 'step_up', 'left' => 9], $this->f->audit->events[0]->details);
        self::assertCount(1, $this->f->outbox->queued);
        self::assertSame(EmailTemplates::STAFF_SECURITY_CHANGE, $this->f->outbox->queued[0]['template']);
        self::assertSame('recovery_code_used', $this->f->outbox->queued[0]['parameters']['change']);
        self::assertSame(self::EMAIL, $this->f->outbox->queued[0]['to']);
        foreach ($this->codes as $code) {
            self::assertStringNotContainsString($code, (string) json_encode($this->f->outbox->queued), 'never the code');
            self::assertStringNotContainsString($code, (string) json_encode(array_map(static fn ($e) => $e->details, $this->f->audit->events)));
        }
    }

    public function testStepUpRefusesAnythingElseWithoutSpendingACode(): void
    {
        foreach (['', '12345', '1234567', 'not-a-code', str_repeat('A', 16) . '!', str_repeat('A', 65), 'AAAA-AAAA-AAAA-AAAA'] as $bad) {
            self::assertFalse($this->secondFactor->verifyStepUp($this->staffId, $bad, AuditFixtures::client()), $bad);
        }
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
        $otherMember = ($this->staffId[0] === '0' ? '1' : '0') . substr($this->staffId, 1);
        self::assertFalse($this->secondFactor->verifyStepUp($otherMember, $this->codes[1], AuditFixtures::client()), "another member's code");
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
        self::assertSame([], $this->f->audit->types());
    }

    public function testStatusShowsCodesLeft(): void
    {
        self::assertSame(['totp_enabled' => true, 'recovery_codes_left' => 10], $this->recovery->status($this->staffId));
        $this->secondFactor->verifyStepUp($this->staffId, $this->codes[3], AuditFixtures::client());
        self::assertSame(['totp_enabled' => true, 'recovery_codes_left' => 9], $this->recovery->status($this->staffId));
        self::assertSame(['totp_enabled' => false, 'recovery_codes_left' => 0], $this->recovery->status(str_repeat('a', 32)));
    }

    public function testANewSetNeedsPasswordAndACurrentCodeAndReplacesTheOldOne(): void
    {
        $new = $this->recovery->regenerate($this->staffId, StaffPasskeyFixtures::PASSWORD, $this->f->totpCode($this->staffId), AuditFixtures::client());

        self::assertCount(10, $new);
        self::assertCount(10, array_unique($new));
        self::assertSame([], array_intersect($new, $this->codes));
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
        self::assertFalse($this->secondFactor->verifyStepUp($this->staffId, $this->codes[0], AuditFixtures::client()), 'T-62: the old set stops working');
        self::assertTrue($this->secondFactor->verifyStepUp($this->staffId, $new[0], AuditFixtures::client()));
        foreach (array_keys($this->f->credentials->recoveryCodes) as $stored) {
            self::assertNotContains($stored, $new, 'stored only as hashes');
        }
        self::assertSame([AuditEventType::STAFF_RECOVERY_CODES_REGENERATED, AuditEventType::STAFF_RECOVERY_CODE_USED], $this->f->audit->types());
        self::assertSame('recovery_codes_regenerated', $this->f->outbox->queued[0]['parameters']['change']);
    }

    public function testAnUnusedRecoveryCodeCanStandInForThePhone(): void
    {
        $new = $this->recovery->regenerate($this->staffId, StaffPasskeyFixtures::PASSWORD, $this->codes[9], AuditFixtures::client());

        self::assertCount(10, $new);
        self::assertSame([AuditEventType::STAFF_RECOVERY_CODE_USED, AuditEventType::STAFF_RECOVERY_CODES_REGENERATED], $this->f->audit->types());
    }

    public function testAWrongPasswordNeverSpendsTheRecoveryCode(): void
    {
        $this->expectRefused(StaffRecoveryCodesRefused::STEP_UP, fn () => $this->recovery->regenerate($this->staffId, 'wrong password entirely', $this->codes[0], AuditFixtures::client()));
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
        self::assertTrue($this->secondFactor->verifyStepUp($this->staffId, $this->codes[0], AuditFixtures::client()), 'still unused');

        $this->expectRefused(StaffRecoveryCodesRefused::STEP_UP, fn () => $this->recovery->regenerate($this->staffId, StaffPasskeyFixtures::PASSWORD, '000000', AuditFixtures::client()));
        self::assertContains(AuditEventType::STAFF_RECOVERY_CODES_REFUSED, $this->f->audit->types());
        self::assertSame(['subject' => $this->staffId, 'reason' => 'step_up_failed'], $this->f->audit->events[0]->details);
    }

    public function testLimitedToFiveAttemptsPerMember(): void
    {
        for ($i = 0; $i < StaffRecoveryCodes::ATTEMPTS; $i++) {
            $this->expectRefused(StaffRecoveryCodesRefused::STEP_UP, fn () => $this->recovery->regenerate($this->staffId, 'wrong password entirely', '000000', AuditFixtures::client()));
        }
        $this->expectRefused(StaffRecoveryCodesRefused::THROTTLED, fn () => $this->recovery->regenerate($this->staffId, StaffPasskeyFixtures::PASSWORD, $this->f->totpCode($this->staffId), AuditFixtures::client()));
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
    }

    public function testOnlyForAMemberWithAConfirmedAuthenticator(): void
    {
        unset($this->f->credentials->totp[$this->staffId]);
        $this->expectRefused(StaffRecoveryCodesRefused::NOT_SET_UP, fn () => $this->recovery->regenerate($this->staffId, StaffPasskeyFixtures::PASSWORD, $this->codes[0], AuditFixtures::client()));
        self::assertSame(10, $this->f->credentials->recoveryCodesLeft($this->staffId));
    }

    private function expectRefused(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('expected StaffRecoveryCodesRefused ' . $reason);
        } catch (StaffRecoveryCodesRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
