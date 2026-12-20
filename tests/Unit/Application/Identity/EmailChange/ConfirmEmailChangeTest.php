<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\EmailChange;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\EmailChange\ConfirmEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\EmailChangeRefused;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\EmailChangeHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SRS IAM-015; THREAT-MODEL-IDENTITY §6.34, T-72, T-73, T-75. */
final class ConfirmEmailChangeTest extends TestCase
{
    private EmailChangeHarness $h;

    protected function setUp(): void
    {
        $this->h = new EmailChangeHarness();
    }

    public function testConfirmingMovesTheAddressAndMailsA48HourUndoLinkToTheOldOne(): void
    {
        $token = (string) $this->h->ask('ada.new@example.com');
        $this->h->sessions->issue('id-1', 'acct-id-1', AuditFixtures::client());

        $this->h->confirmations->confirm(['token' => $token], AuditFixtures::client());

        self::assertSame('ada.new@example.com', $this->h->email());
        self::assertSame((new EmailAddress('ada.new@example.com'))->hash(), $this->h->identities->identities['id-1']['lookup']);
        $undo = $this->h->lastMail(EmailTemplates::EMAIL_CHANGED);
        self::assertSame('ada@example.ng', $undo['to'], 'the undo link goes to the OLD address');
        self::assertSame('a***@e***.com', $undo['parameters']['new_email'], 'the new address only masked');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $undo['parameters']['token']);
        $change = array_values($this->h->store->changes)[0];
        self::assertSame(hash('sha256', $undo['parameters']['token']), $change['revert_hash'], 'D-2');
        self::assertEquals(new \DateTimeImmutable('2026-12-22 09:00:00 UTC'), $change['revert_expires_at']);
        self::assertSame(['ada@example.ng', (new EmailAddress('ada@example.ng'))->hash()], [$change['old_email'], $change['old_email_lookup']]);
        self::assertSame('id-1', $this->h->identities->reservedBy((new EmailAddress('ada@example.ng'))->hash(), $this->h->clock->now()), 'T-72: the old address stays reserved');
        self::assertCount(1, $this->h->sessionStore->sessions, 'sessions are kept');
        self::assertContains(AuditEventType::EMAIL_CHANGED, $this->h->audit->types());
    }

    public function testALinkWorksOnce(): void
    {
        $token = (string) $this->h->ask('ada.new@example.com');
        $this->h->confirmations->confirm(['token' => $token], AuditFixtures::client());

        $this->assertLinkInvalid($token);
    }

    public function testALinkExpiresAfter24Hours(): void
    {
        $token = (string) $this->h->ask('ada.new@example.com');
        $this->h->clock->advance('+24 hours');

        $this->assertLinkInvalid($token);
        self::assertSame('ada@example.ng', $this->h->email());
    }

    public function testAnOlderLinkStopsWorkingWhenANewOneIsSent(): void
    {
        $older = (string) $this->h->ask('first@example.com');
        $this->h->ask('second@example.com');

        $this->assertLinkInvalid($older);
    }

    public function testASuspendedAccountCannotConfirm(): void
    {
        $token = (string) $this->h->ask('ada.new@example.com');
        $this->h->identities->identities['id-1']['status'] = 'suspended';

        $this->assertLinkInvalid($token);
    }

    public function testAnAddressTakenSinceTheLinkWasSentIsRefusedAndNothingChanges(): void
    {
        $token = (string) $this->h->ask('ada.new@example.com');
        $this->h->add('id-2', 'ada.new@example.com', 'Someone Else');

        try {
            $this->h->confirmations->confirm(['token' => $token], AuditFixtures::client());
            self::fail('Expected a refusal.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::UNAVAILABLE, $e->reason);
        }
        self::assertSame('ada@example.ng', $this->h->email());
        self::assertSame([], $this->h->store->changes);
        self::assertNotContains(EmailTemplates::EMAIL_CHANGED, $this->h->templates());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableTokens(): iterable
    {
        yield 'unknown' => [['token' => str_repeat('A', 43)]];
        yield 'too short' => [['token' => 'abc']];
        yield 'not a string' => [['token' => 42]];
        yield 'missing' => [[]];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('unusableTokens')]
    public function testEveryUnusableLinkGetsTheSameAnswer(array $data): void
    {
        try {
            $this->h->confirmations->confirm($data, AuditFixtures::client());
            self::fail('Expected a refusal.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::LINK_INVALID, $e->reason);
        }
    }

    public function testTwentyTriesPerIpAnHour(): void
    {
        for ($i = 0; $i < ConfirmEmailChange::PER_IP_LIMIT; $i++) {
            try {
                $this->h->confirmations->confirm(['token' => str_repeat('B', 43)], AuditFixtures::client());
            } catch (EmailChangeRefused) {
            }
        }
        try {
            $this->h->confirmations->confirm(['token' => str_repeat('B', 43)], AuditFixtures::client());
            self::fail('Expected throttling.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::THROTTLED, $e->reason);
        }
    }

    public function testTheMaskShowsNoUsableAddressOrDomain(): void
    {
        self::assertSame('a***@e***.ng', ConfirmEmailChange::masked('ada@example.ng'));
        self::assertSame('x***@m***.uk', ConfirmEmailChange::masked('X@Mail.co.UK'));
        self::assertSame('****@b***.ng', ConfirmEmailChange::masked('_a@b.ng'));
        self::assertSame('***', ConfirmEmailChange::masked('nodot@localhost'));
    }

    private function assertLinkInvalid(string $token): void
    {
        try {
            $this->h->confirmations->confirm(['token' => $token], AuditFixtures::client());
            self::fail('Expected the link to be refused.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::LINK_INVALID, $e->reason);
        }
    }
}
