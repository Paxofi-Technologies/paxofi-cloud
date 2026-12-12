<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\PasswordReset;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\HumanCheck;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Identity\PasswordReset\InvalidPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\PasswordResetThrottled;
use PaxofiCloud\Application\Identity\PasswordReset\RequestPasswordReset;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedHumanVerification;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SRS IAM-012; threat model D-2, D-7, T-25. */
final class RequestPasswordResetTest extends TestCase
{
    private const string IP = '198.51.100.7';

    private InMemoryIdentityStore $store;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private ScriptedHumanVerification $human;
    private InMemoryAuditLog $audit;
    private RequestPasswordReset $requests;

    protected function setUp(): void
    {
        $this->store = new InMemoryIdentityStore();
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $this->human = new ScriptedHumanVerification();
        $this->requests = new RequestPasswordReset(
            $this->store,
            $this->outbox,
            new ImmediateTransactions(),
            $this->limiter,
            new FixedClock(new \DateTimeImmutable('2026-12-12 09:00:00 UTC')),
            new ChallengeGate($this->human),
            AuditFixtures::trail($this->audit = new InMemoryAuditLog()),
        );
        self::addIdentity($this->store, 'id-1', 'ada@example.ng', 'active');
    }

    public function testAnActiveAccountGetsAThirtyMinuteLinkStoredOnlyAsAHash(): void
    {
        $this->requests->request(['email' => 'ADA@Example.ng', 'turnstile_token' => 'ok'], ClientContext::ip(self::IP));

        self::assertCount(1, $this->outbox->queued);
        $mail = $this->outbox->queued[0];
        self::assertSame([EmailTemplates::PASSWORD_RESET, 'ADA@example.ng', 'Ada Okafor'], [$mail['template'], $mail['to'], $mail['parameters']['name']]);
        $token = $mail['parameters']['token'];
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token, 'D-1: 256 bits, base64url');
        self::assertSame([hash('sha256', $token)], array_keys($this->store->resetTokens), 'D-2: only the hash is stored');
        self::assertEquals(new \DateTimeImmutable('2026-12-12 09:30:00 UTC'), $this->store->resetTokens[hash('sha256', $token)]['expires_at']);
        self::assertSame([AuditEventType::PASSWORD_RESET_REQUESTED], $this->audit->types());
        self::assertSame([ChallengeGate::PASSWORD_RESET], array_column($this->human->calls, 'action'));
    }

    public function testANewRequestReplacesEveryOlderUnusedLink(): void
    {
        $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));
        $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));

        $newest = $this->outbox->queued[1]['parameters']['token'];
        self::assertSame([hash('sha256', $newest)], array_keys($this->store->resetTokens));
    }

    /** @return iterable<string, array{?string}> */
    public static function addressesThatGetNothing(): iterable
    {
        yield 'unknown address' => [null];
        yield 'sign-up waiting for confirmation' => ['pending_verification'];
        yield 'suspended account' => ['suspended'];
    }

    #[DataProvider('addressesThatGetNothing')]
    public function testOnlyAnActiveAccountGetsALinkAndTheCallerCannotTell(?string $status): void
    {
        if ($status !== null) {
            self::addIdentity($this->store, 'id-2', 'bola@example.ng', $status);
        }

        // D-7: no exception and no different answer; nothing is sent or stored.
        $this->requests->request(['email' => 'bola@example.ng'], ClientContext::ip(self::IP));

        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->store->resetTokens);
        self::assertSame([], $this->audit->types());
    }

    public function testAtMostThreeEmailsAnHourToOneAddress(): void
    {
        for ($i = 1; $i <= RequestPasswordReset::PER_EMAIL_LIMIT; $i++) {
            $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip("198.51.100.{$i}"));
        }

        try {
            $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip('198.51.100.99'));
            self::fail('Expected throttling.');
        } catch (PasswordResetThrottled $e) {
            self::assertSame(RequestPasswordReset::WINDOW_SECONDS, $e->retryAfterSeconds);
        }
        self::assertCount(RequestPasswordReset::PER_EMAIL_LIMIT, $this->outbox->queued);
    }

    public function testThePerIpLimitCountsBeforeAnyLookupOrChallenge(): void
    {
        for ($i = 0; $i < RequestPasswordReset::PER_IP_LIMIT; $i++) {
            $this->requests->request(['email' => "user{$i}@example.ng"], ClientContext::ip(self::IP));
        }
        $checks = count($this->human->calls);

        try {
            $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));
            self::fail('Expected throttling.');
        } catch (PasswordResetThrottled) {
        }
        self::assertCount($checks, $this->human->calls, 'no challenge is verified once throttled');
        self::assertSame([], $this->outbox->queued);
    }

    public function testRateLimitKeysContainNoRawIpOrAddress(): void
    {
        $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));

        $keys = implode(' ', array_keys($this->limiter->hits));
        self::assertStringNotContainsString(self::IP, $keys);
        self::assertStringNotContainsString('ada@example.ng', $keys);
    }

    public function testAFailedBotCheckSendsNothing(): void
    {
        $this->human->result = HumanCheck::Failed;

        try {
            $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));
            self::fail('Expected a challenge.');
        } catch (ChallengeRequired) {
        }
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->store->resetTokens);
    }

    /** @return iterable<string, array{array<array-key, mixed>, array<string, string>}> */
    public static function invalidBodies(): iterable
    {
        yield 'missing email' => [[], ['email' => 'required']];
        yield 'not an address' => [['email' => 'not-an-email'], ['email' => 'invalid']];
        yield 'email not a string' => [['email' => ['ada@example.ng']], ['email' => 'required']];
        yield 'unknown field' => [['email' => 'ada@example.ng', 'password' => 'x'], ['password' => 'unknown_field']];
        yield 'odd field name' => [['email' => 'ada@example.ng', 'Bad Key!' => 1], ['_unknown' => 'unknown_field']];
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, string> $errors
     */
    #[DataProvider('invalidBodies')]
    public function testMalformedRequestsAreRefusedBeforeAnyWork(array $body, array $errors): void
    {
        try {
            $this->requests->request($body, ClientContext::ip(self::IP));
            self::fail('Expected InvalidPasswordReset.');
        } catch (InvalidPasswordReset $e) {
            self::assertSame($errors, $e->errors);
        }
        self::assertSame([], $this->limiter->hits);
        self::assertSame([], $this->outbox->queued);
    }

    public static function addIdentity(InMemoryIdentityStore $store, string $id, string $email, string $status, string $passwordHash = '$argon2id$test$old'): void
    {
        $store->identities[$id] = [
            'id' => $id,
            'email' => $email,
            'lookup' => (new EmailAddress($email))->hash(),
            'full_name' => $id === 'id-1' ? 'Ada Okafor' : 'Bola Ade',
            'phone' => '+2348012345678',
            'password_hash' => $passwordHash,
            'status' => $status,
            'terms' => '2026-10-01',
            'verified_at' => null,
            'account_id' => 'acct-' . $id,
        ];
    }
}
