<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\EmailChange;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\EmailChange\EmailChangeRefused;
use PaxofiCloud\Application\Identity\EmailChange\RevertEmailChange;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\EmailChangeHarness;
use PHPUnit\Framework\TestCase;

/** SRS IAM-015; THREAT-MODEL-IDENTITY §6.34, T-70, T-72, T-73, R-7. */
final class RevertEmailChangeTest extends TestCase
{
    private EmailChangeHarness $h;

    protected function setUp(): void
    {
        $this->h = new EmailChangeHarness();
    }

    public function testUndoRestoresTheAddressEndsEverySessionAndVoidsThePassword(): void
    {
        $undo = $this->h->change('thief@example.com');
        $this->h->clock->advance('+47 hours');
        $this->h->sessions->issue('id-1', 'acct-id-1', AuditFixtures::client());
        $this->h->sessions->issue('id-1', 'acct-id-1', AuditFixtures::client('203.0.113.9'));
        $this->h->mfa->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];

        $this->h->reverts->revert(['token' => $undo], AuditFixtures::client());

        self::assertSame('ada@example.ng', $this->h->email());
        self::assertSame((new EmailAddress('ada@example.ng'))->hash(), $this->h->identities->identities['id-1']['lookup']);
        self::assertSame([], $this->h->sessionStore->sessions, 'every session ends');
        self::assertFalse($this->h->hasher->verify(EmailChangeHarness::PASSWORD, $this->h->identities->identities['id-1']['password_hash']), 'whoever moved the address knew the password');
        self::assertSame(true, $this->h->mfa->totp('id-1')['confirmed'] ?? null, 'R-7: the authenticator is left alone');
        $notice = $this->h->lastMail(EmailTemplates::SECURITY_CHANGE);
        self::assertSame(['ada@example.ng', RevertEmailChange::REVERTED_CHANGE], [$notice['to'], $notice['parameters']['change']]);
        $event = array_slice($this->h->audit->events, -1)[0] ?? null;
        self::assertNotNull($event);
        self::assertSame([AuditEventType::EMAIL_CHANGE_REVERTED, ['sessions_ended' => 2]], [$event->type, $event->details]);
        self::assertNull($this->h->identities->reservedBy((new EmailAddress('ada@example.ng'))->hash(), $this->h->clock->now()));
    }

    public function testTheUndoLinkWorksOnceAndOnlyFor48Hours(): void
    {
        $undo = $this->h->change('thief@example.com');
        $this->h->clock->advance('+48 hours');
        $this->assertLinkInvalid($undo);

        $h = new EmailChangeHarness();
        $again = $h->change('thief@example.com');
        $h->reverts->revert(['token' => $again], AuditFixtures::client());
        try {
            $h->reverts->revert(['token' => $again], AuditFixtures::client());
            self::fail('Expected the link to be refused.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::LINK_INVALID, $e->reason);
        }
    }

    public function testThePendingLinksOfTheIdentityStopWorkingAfterAnUndo(): void
    {
        $undo = $this->h->change('thief@example.com');
        $this->h->store->requests[hash('sha256', str_repeat('C', 43))] = ['identity_id' => 'id-1', 'new_email' => 'x@example.com', 'new_email_lookup' => 'x', 'expires_at' => new \DateTimeImmutable('2026-12-30 UTC'), 'used_at' => null];

        $this->h->reverts->revert(['token' => $undo], AuditFixtures::client());

        self::assertSame([], array_filter($this->h->store->requests, static fn (array $r): bool => $r['used_at'] === null));
    }

    public function testTheOldAddressCannotBeTakenWhileTheUndoLinkWorks(): void
    {
        $this->h->change('thief@example.com');
        $this->h->add('id-2', 'bola@example.ng', 'Bola Ade');

        self::assertNull($this->h->ask('ada@example.ng', 'id-2'), 'T-72: reserved, so nothing is sent');
    }

    public function testIfTheOldAddressWasTakenAnywayNothingChanges(): void
    {
        $undo = $this->h->change('thief@example.com');
        $this->h->add('id-2', 'ada@example.ng', 'Bypass');

        try {
            $this->h->reverts->revert(['token' => $undo], AuditFixtures::client());
            self::fail('Expected a refusal.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::UNAVAILABLE, $e->reason);
        }
        self::assertSame('thief@example.com', $this->h->email());
    }

    private function assertLinkInvalid(string $token): void
    {
        try {
            $this->h->reverts->revert(['token' => $token], AuditFixtures::client());
            self::fail('Expected the link to be refused.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::LINK_INVALID, $e->reason);
        }
    }
}
