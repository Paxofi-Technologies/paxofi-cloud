<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\Setup;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetRefused;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryStaffSessionStore;
use PaxofiCloud\Tests\Support\SoftwareAuthenticator;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** Operator reset of a staff member's sign-in (THREAT-MODEL-IDENTITY.md §6.30, T-64). */
final class StaffSignInResetTest extends TestCase
{
    private StaffPasskeyFixtures $f;
    private StaffSessions $sessions;
    private StaffSignInReset $reset;
    private string $ada;
    /** @var list<string> */
    private array $recoveryCodes;

    protected function setUp(): void
    {
        $this->f = new StaffPasskeyFixtures();
        $this->ada = $this->f->invitations->bootstrap('Ada@Example.test', 'Ada Lovelace', AuditFixtures::client());
        $this->recoveryCodes = $this->f->activate($this->f->lastToken());
        $this->f->scannedSecret($this->ada);
        $this->f->addPasskey($this->ada, new SoftwareAuthenticator(StaffPasskeyFixtures::ORIGIN));
        $this->sessions = new StaffSessions(new InMemoryStaffSessionStore(), $this->f->directory, $this->f->clock);
        $this->reset = new StaffSignInReset($this->f->store, $this->f->credentials, $this->sessions, new ImmediateTransactions(), $this->f->outbox, $this->f->clock, AuditFixtures::trail($this->f->audit));
        $this->f->audit->events = [];
    }

    public function testResetClearsEverySignInMethodEndsSessionsAndSendsAFreshLink(): void
    {
        $this->sessions->issue($this->ada);
        $this->sessions->issue($this->ada);
        $roles = $this->f->directory->activeRoles($this->ada);
        $before = count($this->f->outbox->queued);

        self::assertSame($this->ada, $this->reset->reset('ada@example.TEST', AuditFixtures::client()));

        self::assertSame('invited', $this->f->directory->members[$this->ada]);
        self::assertArrayNotHasKey($this->ada, $this->f->credentials->passwords);
        self::assertArrayNotHasKey($this->ada, $this->f->credentials->totp);
        self::assertSame(0, $this->f->credentials->recoveryCodesLeft($this->ada));
        self::assertSame(['sign_in_reset'], array_values(array_unique(array_column($this->f->store->passkeys, 'disabled'))));
        self::assertSame([], $this->sessions->listFor($this->ada));
        self::assertSame($roles, $this->f->directory->activeRoles($this->ada), 'roles are kept');

        self::assertCount($before + 1, $this->f->outbox->queued);
        $mail = $this->f->outbox->queued[$before];
        self::assertSame(EmailTemplates::STAFF_SIGN_IN_RESET, $mail['template']);
        self::assertSame('Ada@example.test', $mail['to'], 'the stored address, not the one typed');
        $token = $mail['parameters']['token'] ?? '';
        self::assertNotNull($this->f->store->openInvitationForUpdate(hash('sha256', $token), $this->f->clock->now()->modify('+23 hours')));

        $events = $this->f->audit->events;
        $last = end($events);
        self::assertNotFalse($last);
        self::assertSame(AuditEventType::STAFF_SIGN_IN_RESET, $last->type);
        self::assertSame(['subject' => $this->ada, 'via' => 'operator', 'sessions_ended' => 2], $last->details);
        self::assertStringNotContainsString($token, (string) json_encode(array_map(static fn ($e) => $e->details, $this->f->audit->events)));
    }

    public function testTheMemberSetsUpAgainWithTheLinkAndOldCodesNeverWork(): void
    {
        $this->reset->reset('ada@example.test', AuditFixtures::client());

        $fresh = $this->f->activate($this->f->lastToken());

        self::assertSame('active', $this->f->directory->members[$this->ada]);
        self::assertCount(10, $fresh);
        self::assertFalse($this->f->secondFactor->verifyRecoveryCode($this->ada, $this->recoveryCodes[0]), 'codes from before the reset are gone');
        self::assertTrue($this->f->secondFactor->verifyRecoveryCode($this->ada, $fresh[0]));
        self::assertContains(StaffRole::SecurityAdmin, $this->f->directory->activeRoles($this->ada));
    }

    public function testOnlyAnActiveMemberWithThatAddressCanBeReset(): void
    {
        $bob = $this->f->invitations->invite($this->ada, 'bob@example.test', 'Bob Smith', StaffRole::Support, AuditFixtures::client());

        foreach (['nobody@example.test', 'bob@example.test', 'not an address'] as $email) {
            try {
                $this->reset->reset($email, AuditFixtures::client());
                self::fail('expected a refusal for ' . $email);
            } catch (StaffSignInResetRefused $e) {
                self::assertSame(StaffSignInReset::NOT_ACTIVE, $e->reason);
            }
        }
        self::assertSame('invited', $this->f->directory->members[$bob]);
        self::assertSame('active', $this->f->directory->members[$this->ada]);
        self::assertSame(
            [AuditEventType::STAFF_SIGN_IN_RESET_REFUSED, AuditEventType::STAFF_SIGN_IN_RESET_REFUSED, AuditEventType::STAFF_SIGN_IN_RESET_REFUSED],
            array_slice($this->f->audit->types(), -3),
        );
    }
}
