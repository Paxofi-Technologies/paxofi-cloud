<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\PasswordReset;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\PasswordReset\InvalidPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\PasswordResetThrottled;
use PaxofiCloud\Application\Identity\PasswordReset\RequestPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\ResetLinkInvalid;
use PaxofiCloud\Application\Identity\PasswordReset\ResetPassword;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedBreachCheck;
use PaxofiCloud\Tests\Support\ScriptedHumanVerification;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SRS IAM-012; threat model D-2, D-8, T-25 (PasswordResetTokenTest). */
final class PasswordResetTokenTest extends TestCase
{
    private const string IP = '198.51.100.7';
    private const string NEW_PASSWORD = 'A brand new passphrase';

    private InMemoryIdentityStore $store;
    private RecordingOutbox $outbox;
    private RecordingOutbox $alerts;
    private MutableClock $clock;
    private CountingPasswordHasher $hasher;
    private ScriptedRateLimiter $limiter;
    private InMemorySessionStore $sessionStore;
    private Sessions $sessions;
    private InMemoryAuditLog $audit;
    private RequestPasswordReset $requests;

    protected function setUp(): void
    {
        $this->store = new InMemoryIdentityStore();
        $this->outbox = new RecordingOutbox();
        $this->alerts = new RecordingOutbox();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-12 09:00:00 UTC'));
        $this->hasher = new CountingPasswordHasher();
        $this->limiter = new ScriptedRateLimiter();
        $this->sessionStore = new InMemorySessionStore();
        $this->sessions = new Sessions($this->sessionStore, $this->clock);
        $this->audit = new InMemoryAuditLog();
        $this->requests = new RequestPasswordReset($this->store, $this->outbox, new ImmediateTransactions(), new ScriptedRateLimiter(), $this->clock, new ChallengeGate(new ScriptedHumanVerification()), AuditFixtures::trail());
        RequestPasswordResetTest::addIdentity($this->store, 'id-1', 'ada@example.ng', 'active');
    }

    public function testAValidLinkSetsTheNewPasswordEndsEverySessionAndAlertsTheOwner(): void
    {
        $this->sessions->issue('id-1', 'acct-id-1', ClientContext::ip('203.0.113.5'));
        $this->sessions->issue('id-1', 'acct-id-1', ClientContext::ip('203.0.113.6'));
        $this->sessions->issue('someone-else', 'acct-x', ClientContext::ip('203.0.113.7'));

        $this->reset(['token' => $this->link(), 'password' => self::NEW_PASSWORD]);

        self::assertTrue($this->hasher->verify(self::NEW_PASSWORD, $this->store->identities['id-1']['password_hash']));
        self::assertSame([], $this->sessionStore->forIdentity('id-1'), 'D-8: every session of the account ends');
        self::assertCount(1, $this->sessionStore->sessions, 'other people\'s sessions are untouched');
        self::assertSame([AuditEventType::PASSWORD_RESET], $this->audit->types());
        self::assertSame(['sessions_ended' => 2], $this->audit->events[0]->details);
        self::assertSame('id-1', $this->audit->events[0]->identityId);
        $alert = $this->alerts->queued[0] ?? null;
        self::assertNotNull($alert, 'the owner is told about the reset');
        self::assertSame([EmailTemplates::SECURITY_CHANGE, 'password_reset'], [$alert['template'], $alert['parameters']['change']]);
    }

    public function testALinkWorksOnlyOnce(): void
    {
        $token = $this->link();
        $this->reset(['token' => $token, 'password' => self::NEW_PASSWORD]);

        $this->expectException(ResetLinkInvalid::class);
        $this->reset(['token' => $token, 'password' => 'Yet another passphrase']);
    }

    public function testALinkExpiresAfterThirtyMinutes(): void
    {
        $token = $this->link();
        $this->clock->advance('+' . RequestPasswordReset::TOKEN_TTL_SECONDS . ' seconds');

        $this->expectException(ResetLinkInvalid::class);
        $this->reset(['token' => $token, 'password' => self::NEW_PASSWORD]);
    }

    public function testAnOlderLinkStopsWorkingOnceANewOneIsSent(): void
    {
        $older = $this->link();
        $newer = $this->link();

        try {
            $this->reset(['token' => $older, 'password' => self::NEW_PASSWORD]);
            self::fail('The older link must not work.');
        } catch (ResetLinkInvalid) {
        }
        $this->reset(['token' => $newer, 'password' => self::NEW_PASSWORD]);
        self::assertTrue($this->hasher->verify(self::NEW_PASSWORD, $this->store->identities['id-1']['password_hash']));
    }

    public function testASuspendedAccountCannotUseALinkSentBeforeTheSuspension(): void
    {
        $token = $this->link();
        $this->store->identities['id-1']['status'] = 'suspended';

        $this->expectException(ResetLinkInvalid::class);
        $this->reset(['token' => $token, 'password' => self::NEW_PASSWORD]);
    }

    public function testATokenIsLookedUpByItsHashOnly(): void
    {
        $token = $this->link();
        self::assertArrayNotHasKey($token, $this->store->resetTokens, 'D-2');

        // Presenting the stored hash as if it were the token fails.
        $this->expectException(ResetLinkInvalid::class);
        $this->reset(['token' => substr(hash('sha256', $token), 0, 43), 'password' => self::NEW_PASSWORD]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableTokens(): iterable
    {
        yield 'missing' => [null];
        yield 'not a string' => [123];
        yield 'too short' => [str_repeat('a', 42)];
        yield 'bad characters' => [str_repeat('a', 42) . '='];
        yield 'unknown' => [str_repeat('a', 43)];
    }

    #[DataProvider('unusableTokens')]
    public function testEveryUnusableLinkFailsTheSameWay(mixed $token): void
    {
        $this->link();
        $before = $this->store->identities['id-1']['password_hash'];
        $body = ['password' => self::NEW_PASSWORD];
        if ($token !== null) {
            $body['token'] = $token;
        }

        try {
            $this->reset($body);
            self::fail('Expected ResetLinkInvalid.');
        } catch (ResetLinkInvalid) {
        }
        self::assertSame($before, $this->store->identities['id-1']['password_hash']);
        self::assertSame([], $this->audit->types());
    }

    public function testABreachedPasswordIsRefusedAndTheLinkStillWorks(): void
    {
        $token = $this->link();

        try {
            $this->reset(['token' => $token, 'password' => self::NEW_PASSWORD], new ScriptedBreachCheck(true));
            self::fail('Expected InvalidPasswordReset.');
        } catch (InvalidPasswordReset $e) {
            self::assertSame(['password' => 'breached'], $e->errors);
        }
        self::assertSame(0, $this->hasher->hashes, 'nothing is hashed for a refused password');

        $this->reset(['token' => $token, 'password' => 'A different passphrase']);
        self::assertTrue($this->hasher->verify('A different passphrase', $this->store->identities['id-1']['password_hash']));
    }

    public function testABreachCheckOutageDoesNotBlockTheReset(): void
    {
        $this->reset(['token' => $this->link(), 'password' => self::NEW_PASSWORD], new ScriptedBreachCheck(null));

        self::assertTrue($this->hasher->verify(self::NEW_PASSWORD, $this->store->identities['id-1']['password_hash']));
    }

    /** @return iterable<string, array{array<array-key, mixed>, array<string, string>}> */
    public static function invalidBodies(): iterable
    {
        $token = str_repeat('a', 43);
        yield 'short password' => [['token' => $token, 'password' => 'short'], ['password' => 'too_short']];
        yield 'long password' => [['token' => $token, 'password' => str_repeat('a', 129)], ['password' => 'too_long']];
        yield 'control character' => [['token' => $token, 'password' => "twelve chars\x07ok"], ['password' => 'invalid_characters']];
        yield 'missing password' => [['token' => $token], ['password' => 'required']];
        yield 'unknown field' => [['token' => $token, 'password' => self::NEW_PASSWORD, 'email' => 'x'], ['email' => 'unknown_field']];
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, string> $errors
     */
    #[DataProvider('invalidBodies')]
    public function testMalformedInputIsRefusedBeforeTheLimitOrAnyHash(array $body, array $errors): void
    {
        try {
            $this->reset($body);
            self::fail('Expected InvalidPasswordReset.');
        } catch (InvalidPasswordReset $e) {
            self::assertSame($errors, $e->errors);
        }
        self::assertSame([], $this->limiter->hits);
        self::assertSame(0, $this->hasher->hashes);
    }

    public function testThePerIpLimitRunsBeforeAnyHash(): void
    {
        for ($i = 0; $i < ResetPassword::PER_IP_LIMIT; $i++) {
            try {
                $this->reset(['token' => str_repeat('b', 43), 'password' => self::NEW_PASSWORD]);
            } catch (ResetLinkInvalid) {
            }
        }
        $hashes = $this->hasher->hashes;

        try {
            $this->reset(['token' => $this->link(), 'password' => self::NEW_PASSWORD]);
            self::fail('Expected throttling.');
        } catch (PasswordResetThrottled $e) {
            self::assertSame(ResetPassword::WINDOW_SECONDS, $e->retryAfterSeconds);
        }
        self::assertSame($hashes, $this->hasher->hashes);
        self::assertStringNotContainsString(self::IP, implode(' ', array_keys($this->limiter->hits)));
    }

    /** Sends a reset link to Ada and returns its token. */
    private function link(): string
    {
        $this->requests->request(['email' => 'ada@example.ng'], ClientContext::ip(self::IP));
        $last = $this->outbox->queued[count($this->outbox->queued) - 1];

        return $last['parameters']['token'];
    }

    /** @param array<array-key, mixed> $body */
    private function reset(array $body, ?ScriptedBreachCheck $breaches = null): void
    {
        (new ResetPassword(
            $this->store,
            $this->hasher,
            $breaches ?? new ScriptedBreachCheck(),
            new ImmediateTransactions(),
            $this->limiter,
            $this->clock,
            $this->sessions,
            AuditFixtures::alerts($this->store, $this->alerts),
            AuditFixtures::trail($this->audit),
        ))->reset($body, ClientContext::ip(self::IP));
    }
}
