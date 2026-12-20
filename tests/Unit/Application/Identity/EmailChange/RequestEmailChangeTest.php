<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\EmailChange;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\EmailChange\EmailChangeRefused;
use PaxofiCloud\Application\Identity\EmailChange\RequestEmailChange;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\EmailChangeHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SRS IAM-015; THREAT-MODEL-IDENTITY §6.34, T-70, T-71, T-74. */
final class RequestEmailChangeTest extends TestCase
{
    private EmailChangeHarness $h;

    protected function setUp(): void
    {
        $this->h = new EmailChangeHarness();
    }

    public function testAFreeAddressGetsA24HourLinkStoredOnlyAsAHashAndTheCurrentAddressIsTold(): void
    {
        $token = $this->h->ask('Ada.New@Example.com');

        self::assertNotNull($token);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token, 'D-1');
        $confirm = $this->h->lastMail(EmailTemplates::EMAIL_CHANGE_CONFIRM);
        self::assertSame('Ada.New@example.com', $confirm['to']);
        self::assertSame([hash('sha256', $token)], array_keys($this->h->store->requests), 'D-2: only the hash is stored');
        $stored = $this->h->store->requests[hash('sha256', $token)];
        self::assertEquals(new \DateTimeImmutable('2026-12-21 09:00:00 UTC'), $stored['expires_at']);
        self::assertSame((new EmailAddress('ada.new@example.com'))->hash(), $stored['new_email_lookup']);

        $notice = $this->h->lastMail(EmailTemplates::SECURITY_CHANGE);
        self::assertSame(['ada@example.ng', RequestEmailChange::REQUESTED_CHANGE], [$notice['to'], $notice['parameters']['change']]);
        self::assertSame('ada@example.ng', $this->h->email(), 'nothing changes before the confirmation');
        self::assertSame([AuditEventType::EMAIL_CHANGE_REQUESTED, AuditEvent::SUCCESS], [$this->h->audit->events[0]->type, $this->h->audit->events[0]->outcome]);
    }

    /** @return iterable<string, array{string}> */
    public static function unavailableAddresses(): iterable
    {
        yield 'another active account' => ['active'];
        yield 'a sign-up waiting for confirmation' => ['pending_verification'];
        yield 'a suspended account' => ['suspended'];
    }

    #[DataProvider('unavailableAddresses')]
    public function testATakenAddressGetsNothingAndTheCallerCannotTell(string $status): void
    {
        $this->h->add('id-2', 'bola@example.ng', 'Bola Ade', $status);

        $token = $this->h->ask('bola@example.ng');

        self::assertNull($token, 'T-71: no email to a taken address');
        self::assertSame([], $this->h->store->requests);
        self::assertSame([EmailTemplates::SECURITY_CHANGE], $this->h->templates(), 'the owner is still told, exactly as for a free address');
        $event = $this->h->audit->events[0];
        self::assertSame([AuditEventType::EMAIL_CHANGE_REQUESTED, AuditEvent::FAILURE, ['reason' => 'address_unavailable']], [$event->type, $event->outcome, $event->details]);
    }

    public function testAnAddressReservedBySomeoneElsesUndoWindowGetsNothing(): void
    {
        $this->h->identities->reservations[(new EmailAddress('old@example.ng'))->hash()] = ['identity_id' => 'id-9', 'until' => new \DateTimeImmutable('2026-12-21 09:00:00 UTC')];

        self::assertNull($this->h->ask('old@example.ng'), 'T-72');
        self::assertSame([], $this->h->store->requests);
    }

    public function testTheSameAddressIsRefusedWhateverItsCase(): void
    {
        try {
            $this->h->ask('ADA@example.NG');
            self::fail('Expected a refusal.');
        } catch (EmailChangeRefused $e) {
            self::assertSame([EmailChangeRefused::INVALID, ['email' => 'unchanged']], [$e->reason, $e->errors]);
        }
        self::assertSame([], $this->h->outbox->queued);
    }

    public function testAWrongPasswordChangesNothingAndSendsNothing(): void
    {
        try {
            $this->h->requests->request('id-1', ['email' => 'new@example.com', 'password' => 'wrong'], AuditFixtures::client());
            self::fail('Expected the step-up to refuse.');
        } catch (InvalidMfaInput $e) {
            self::assertSame(['password' => 'incorrect'], $e->errors);
        }
        self::assertSame([], $this->h->store->requests);
        self::assertNotContains(EmailTemplates::EMAIL_CHANGE_CONFIRM, $this->h->templates());
    }

    public function testWithTwoStepOnTheCodeIsRequiredToo(): void
    {
        $this->h->mfa->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];

        try {
            $this->h->requests->request('id-1', ['email' => 'new@example.com', 'password' => EmailChangeHarness::PASSWORD], AuditFixtures::client());
            self::fail('Expected the step-up to ask for a code.');
        } catch (InvalidMfaInput $e) {
            self::assertArrayHasKey('code', $e->errors);
        }
        self::assertSame([], $this->h->store->requests);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function badInput(): iterable
    {
        yield 'missing address' => [['password' => 'x'], ['email' => 'required']];
        yield 'not an address' => [['email' => 'not-an-email', 'password' => 'x'], ['email' => 'invalid']];
        yield 'header injection' => [['email' => "a@b.ng\r\nBcc: c@d.ng", 'password' => 'x'], ['email' => 'invalid']];
        yield 'unknown field' => [['email' => 'a@b.ng', 'password' => 'x', 'identity_id' => 'id-2'], ['identity_id' => 'unknown_field']];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $errors
     */
    #[DataProvider('badInput')]
    public function testMalformedInputIsRefusedBeforeAnyLimitOrPasswordCheck(array $data, array $errors): void
    {
        try {
            $this->h->requests->request('id-1', $data, AuditFixtures::client());
            self::fail('Expected a refusal.');
        } catch (EmailChangeRefused $e) {
            self::assertSame([EmailChangeRefused::INVALID, $errors], [$e->reason, $e->errors]);
        }
        self::assertSame([], $this->h->limiter->hits);
        self::assertSame([], $this->h->hasher->verified, 'no Argon2id work for malformed input');
    }

    public function testAtMostFivePerIdentityAnHourCountedBeforeThePasswordCheck(): void
    {
        for ($i = 1; $i <= RequestEmailChange::PER_IDENTITY_LIMIT; $i++) {
            $this->h->ask("new{$i}@example.com");
        }
        $verified = count($this->h->hasher->verified);

        try {
            $this->h->ask('new9@example.com');
            self::fail('Expected throttling.');
        } catch (EmailChangeRefused $e) {
            self::assertSame([EmailChangeRefused::THROTTLED, RequestEmailChange::WINDOW_SECONDS], [$e->reason, $e->retryAfterSeconds]);
        }
        self::assertCount($verified, $this->h->hasher->verified);
    }

    public function testAtMostThreeConfirmationEmailsAnHourToOneAddress(): void
    {
        $this->h->add('id-2', 'bola@example.ng', 'Bola Ade');
        $this->h->ask('target@example.com');
        $this->h->ask('target@example.com');
        $this->h->ask('target@example.com', 'id-2');

        try {
            $this->h->ask('target@example.com', 'id-2');
            self::fail('Expected throttling.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::THROTTLED, $e->reason);
        }
        self::assertCount(RequestEmailChange::PER_ADDRESS_LIMIT, array_filter($this->h->templates(), static fn (string $t): bool => $t === EmailTemplates::EMAIL_CHANGE_CONFIRM));
    }

    public function testANewRequestReplacesTheOlderUnusedLink(): void
    {
        $this->h->ask('first@example.com');
        $second = $this->h->ask('second@example.com');

        self::assertSame([hash('sha256', (string) $second)], array_keys($this->h->store->requests));
    }

    public function testNoSecondChangeWhileAnUndoWindowIsOpen(): void
    {
        $this->h->change('first@example.com');

        try {
            $this->h->ask('second@example.com');
            self::fail('Expected the cooldown.');
        } catch (EmailChangeRefused $e) {
            self::assertSame(EmailChangeRefused::COOLDOWN, $e->reason);
        }

        $this->h->clock->advance('+48 hours');
        self::assertNotNull($this->h->ask('second@example.com'), 'allowed again once the undo link has expired');
    }

    public function testRateLimitKeysHoldNoRawAddress(): void
    {
        $this->h->ask('secret.person@example.com');

        self::assertStringNotContainsString('secret.person', implode(' ', array_keys($this->h->limiter->hits)));
    }
}
