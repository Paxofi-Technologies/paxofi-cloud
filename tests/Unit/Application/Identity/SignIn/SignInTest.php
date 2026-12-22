<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\SignIn;

use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryMfaResetStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PHPUnit\Framework\TestCase;
use PaxofiCloud\Application\Contracts\HumanCheck;
use PaxofiCloud\Application\Contracts\PasswordRehashPolicy;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Identity\Challenge\ChallengeUnavailable;
use PaxofiCloud\Application\Identity\Mfa\CompleteMfaSignIn;
use PaxofiCloud\Application\Identity\Mfa\MfaPending;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\AccountUnavailable;
use PaxofiCloud\Application\Identity\SignIn\EmailNotVerified;
use PaxofiCloud\Application\Identity\SignIn\InvalidCredentials;
use PaxofiCloud\Application\Identity\SignIn\InvalidSignIn;
use PaxofiCloud\Application\Identity\SignIn\SignIn;
use PaxofiCloud\Application\Identity\SignIn\SignInThrottled;
use PaxofiCloud\Infrastructure\Identity\Argon2idPasswordHasher;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemoryMfaChallengeStore;
use PaxofiCloud\Tests\Support\InMemoryMfaStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\InMemorySignInThrottle;
use PaxofiCloud\Tests\Support\MfaFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedHumanVerification;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** SRS IAM-005, IAM-006, IAM-009; threat model §6.11, T-07, T-08, T-09, T-11, T-18, D-3, D-7. */
final class SignInTest extends TestCase
{
    private const string PASSWORD = 'Sup3r secret passphrase';
    private const string IP = '198.51.100.7';

    private InMemoryIdentityStore $store;
    private CountingPasswordHasher $hasher;
    private ScriptedRateLimiter $limiter;
    private InMemorySignInThrottle $throttle;
    private InMemorySessionStore $sessionStore;
    private RecordingLogger $logger;
    private ScriptedHumanVerification $human;
    private InMemoryMfaStore $mfaStore;
    private bool $needsRehash = false;
    private SignIn $signIn;

    private InMemoryAuditLog $audit;
    private RecordingOutbox $alertOutbox;
    private MfaResets $mfaResets;
    private InMemoryMfaResetStore $resetStore;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryIdentityStore();
        $this->hasher = new CountingPasswordHasher();
        $this->limiter = new ScriptedRateLimiter();
        $this->throttle = new InMemorySignInThrottle();
        $this->sessionStore = new InMemorySessionStore();
        $this->logger = new RecordingLogger();
        $this->human = new ScriptedHumanVerification();
        $rehash = new class ($this) implements PasswordRehashPolicy {
            public function __construct(private SignInTest $test)
            {
            }

            public function needsRehash(string $hash): bool
            {
                return $this->test->rehashWanted();
            }
        };
        $clock = new MutableClock(new \DateTimeImmutable('2026-10-26 09:00:00 UTC'));
        $sessions = new Sessions($this->sessionStore, $clock);
        $this->mfaStore = new InMemoryMfaStore();
        $this->signIn = new SignIn(
            $this->store,
            $this->hasher,
            $rehash,
            $this->limiter,
            $this->throttle,
            $sessions,
            $this->logger,
            new ChallengeGate($this->human),
            new MfaSettings($this->mfaStore, $this->store, $this->hasher, new ScriptedRateLimiter(), $clock, MfaFixtures::crypto(), AuditFixtures::trail(), AuditFixtures::alerts()),
            new CompleteMfaSignIn(new InMemoryMfaChallengeStore(), $this->mfaStore, $this->store, $sessions, $clock, $this->logger, MfaFixtures::crypto(), AuditFixtures::trail(), AuditFixtures::alerts()),
            AuditFixtures::trail($this->audit = new InMemoryAuditLog()),
            AuditFixtures::alerts($this->store, $this->alertOutbox = new RecordingOutbox()),
            $this->mfaResets = new MfaResets(
                $this->resetStore = new InMemoryMfaResetStore($this->store, $this->mfaStore),
                new ImmediateTransactions(),
                new ScriptedRateLimiter(),
                $this->clock = $clock,
                new StaffAuthorizer(new InMemoryStaffDirectory(), AuditFixtures::trail()),
                static fn (string $staffId, string $code, ClientContext $client): bool => false,
                new RecordingOutbox(),
                $sessions,
                AuditFixtures::alerts($this->store, new RecordingOutbox()),
                AuditFixtures::trail(),
            ),
        );
        $this->addIdentity('active');
    }

    public function rehashWanted(): bool
    {
        return $this->needsRehash;
    }

    public function testCorrectPasswordIssuesASessionForTheIdentityAndItsAccount(): void
    {
        $issued = $this->issued(self::form(), self::IP, 'Firefox', null);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $issued->sessionId);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $issued->csrfToken);
        self::assertSame(['id-1', 'acct-1'], [$issued->session->identityId, $issued->session->accountId]);
        self::assertSame([hash('sha256', $issued->sessionId)], array_keys($this->sessionStore->sessions), 'Only the hash of the ID is a key (T-20)');
        self::assertSame(Sessions::IDLE_SECONDS, $this->sessionStore->ttls[hash('sha256', $issued->sessionId)]);
    }

    public function testEmailIsMatchedCaseInsensitively(): void
    {
        $issued = $this->issued(self::form('ADA@Example.NG'), self::IP, '', null);

        self::assertSame('id-1', $issued->session->identityId);
    }

    public function testWrongPasswordAndUnknownEmailFailTheSameWayAndBothVerifyOneHash(): void
    {
        $outcomes = [];
        foreach ([self::form(password: 'not the password'), self::form('nobody@example.ng')] as $form) {
            try {
                $this->issued($form, self::IP, '', null);
                self::fail('Expected sign-in to fail.');
            } catch (InvalidCredentials $e) {
                $outcomes[] = [$e::class, $e->getMessage()];
            }
        }

        self::assertSame($outcomes[0], $outcomes[1], 'T-09: one outcome for both');
        self::assertSame([$this->store->identities['id-1']['password_hash'], SignIn::DUMMY_HASH], $this->hasher->verified, 'D-7: unknown email still costs one verification');
        self::assertSame([], $this->sessionStore->sessions);
    }

    public function testTheDummyHashUsesTheProductionArgon2idParameters(): void
    {
        self::assertFalse((new Argon2idPasswordHasher())->needsRehash(SignIn::DUMMY_HASH));
        self::assertSame('argon2id', password_get_info(SignIn::DUMMY_HASH)['algoName']);
    }

    public function testUnverifiedEmailIsRevealedOnlyAfterTheCorrectPassword(): void
    {
        $this->store->identities['id-1']['status'] = 'pending_verification';

        try {
            $this->issued(self::form(password: 'not the password'), self::IP, '', null);
            self::fail('Expected invalid credentials.');
        } catch (InvalidCredentials) {
        }

        $this->expectException(EmailNotVerified::class);
        $this->issued(self::form(), self::IP, '', null);
    }

    public function testSuspendedIdentityCannotSignIn(): void
    {
        $this->store->identities['id-1']['status'] = 'suspended';

        try {
            $this->issued(self::form(), self::IP, '', null);
            self::fail('Expected the account to be unavailable.');
        } catch (AccountUnavailable) {
        }
        self::assertSame([], $this->sessionStore->sessions);
    }

    public function testFifthFailureFromOneNetworkLocksThatPairOnly(): void
    {
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->issued(self::form(password: 'wrong ' . $i), '198.51.100.' . (10 + $i), '', null);
            } catch (InvalidCredentials) {
            }
        }

        $verifies = count($this->hasher->verified);
        try {
            // Same /24, correct password: still refused, without hashing (T-11).
            $this->issued(self::form(), '198.51.100.200', '', null);
            self::fail('Expected the pair to be locked.');
        } catch (SignInThrottled $e) {
            self::assertSame(30, $e->retryAfterSeconds);
        }
        self::assertSame($verifies, count($this->hasher->verified));

        // T-08: the owner on another network is unaffected.
        $issued = $this->issued(self::form(), '203.0.113.9', '', null);
        self::assertSame('id-1', $issued->session->identityId);
    }

    public function testSuccessClearsThePairsFailures(): void
    {
        for ($i = 0; $i < 4; $i++) {
            try {
                $this->issued(self::form(password: 'wrong'), self::IP, '', null);
            } catch (InvalidCredentials) {
            }
        }
        $this->issued(self::form(), self::IP, '', null);

        self::assertSame([], $this->throttle->failures);
    }

    public function testPerIpLimitRunsBeforeAnyLookupOrHash(): void
    {
        $this->limiter->hits['signin:ip:' . hash('sha256', self::IP)] = SignIn::PER_IP_LIMIT;

        try {
            $this->issued(self::form(), self::IP, '', null);
            self::fail('Expected the IP limit to apply.');
        } catch (SignInThrottled $e) {
            self::assertSame(SignIn::PER_IP_WINDOW_SECONDS, $e->retryAfterSeconds);
        }
        self::assertSame([], $this->hasher->verified);
    }

    public function testManyFailuresAgainstOneAccountAreLoggedWithoutPersonalData(): void
    {
        for ($i = 0; $i <= SignIn::ACCOUNT_ALERT_THRESHOLD; $i++) {
            try {
                $this->issued(self::form(password: 'wrong'), '192.0.2.' . $i, '', null);
            } catch (InvalidCredentials) {
            }
            $this->throttle->unlock();
        }

        self::assertSame([['level' => 'warning', 'message' => 'auth.sign_in.account_failures_high', 'context' => ['identity_id' => 'id-1']]], $this->logger->records);
    }

    public function testNoChallengeIsAskedForBeforeTheThirdFailure(): void
    {
        $this->human->result = HumanCheck::Failed;
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->issued(self::form(password: 'wrong'), self::IP, '', null);
            } catch (InvalidCredentials) {
            }
        }
        $this->issued(self::form(), self::IP, '', null);

        self::assertSame([], $this->human->calls);
    }

    public function testFromTheThirdFailureAPairMustPassTheChallengeBeforeAnyHash(): void
    {
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->issued(self::form(password: 'wrong'), self::IP, '', null);
            } catch (InvalidCredentials) {
            }
        }
        $this->human->result = HumanCheck::Failed;
        $verifies = count($this->hasher->verified);

        try {
            $this->issued(['turnstile_token' => 'tok'] + self::form(), self::IP, '', null);
            self::fail('Expected a challenge.');
        } catch (ChallengeRequired) {
        }
        self::assertSame($verifies, count($this->hasher->verified), 'T-11: no hash without a passed challenge');
        self::assertSame(['token' => 'tok', 'action' => 'sign_in', 'ip' => self::IP], end($this->human->calls));

        $this->human->result = HumanCheck::Passed;
        self::assertSame('id-1', $this->issued(['turnstile_token' => 'tok2'] + self::form(), self::IP, '', null)->session->identityId);
    }

    public function testAccountWideFailuresRequireAChallengeFromEveryNetwork(): void
    {
        for ($i = 0; $i <= SignIn::ACCOUNT_ALERT_THRESHOLD; $i++) {
            try {
                $this->issued(self::form(password: 'wrong'), '192.0.' . $i . '.1', '', null);
            } catch (InvalidCredentials) {
            }
        }
        $this->human->result = HumanCheck::Unavailable;

        $this->expectException(ChallengeUnavailable::class);
        $this->issued(self::form(), '203.0.113.9', '', null);
    }

    public function testWhetherAChallengeIsNeededDoesNotRevealIfTheAccountExists(): void
    {
        $outcomes = [];
        foreach (['ada@example.ng', 'nobody@example.ng'] as $email) {
            for ($i = 0; $i <= SignIn::ACCOUNT_ALERT_THRESHOLD; $i++) {
                try {
                    $this->issued(self::form($email, 'wrong'), '192.0.' . $i . '.1', '', null);
                } catch (InvalidCredentials) {
                }
            }
            $this->human->result = HumanCheck::Failed;
            try {
                $this->issued(self::form($email, 'wrong'), '203.0.113.9', '', null);
                $outcomes[] = 'no challenge';
            } catch (ChallengeRequired) {
                $outcomes[] = 'challenge';
            } catch (InvalidCredentials) {
                $outcomes[] = 'no challenge';
            }
            $this->human->result = HumanCheck::Passed;
        }

        self::assertSame(['challenge', 'challenge'], $outcomes, 'T-09: same for a known and an unknown address');
    }

    public function testOutdatedHashIsReplacedAfterSuccessOnly(): void
    {
        $this->needsRehash = true;
        try {
            $this->issued(self::form(password: 'wrong'), self::IP, '', null);
        } catch (InvalidCredentials) {
        }
        self::assertSame(0, $this->hasher->hashes);

        $this->issued(self::form(), self::IP, '', null);
        self::assertSame(1, $this->hasher->hashes);
        self::assertTrue($this->hasher->verify(self::PASSWORD, $this->store->identities['id-1']['password_hash']));
    }

    public function testSigningInDestroysThePreviousSessionAndIssuesANewId(): void
    {
        $first = $this->issued(self::form(), self::IP, '', null);
        $second = $this->issued(self::form(), self::IP, '', $first->sessionId);

        self::assertNotSame($first->sessionId, $second->sessionId);
        self::assertSame([hash('sha256', $second->sessionId)], array_keys($this->sessionStore->sessions), 'T-18');
    }

    public function testMalformedInputIsRejectedBeforeAnyWork(): void
    {
        try {
            $this->issued(['email' => 'ada@example.ng', 'password' => self::PASSWORD, 'role' => 'admin'], self::IP, '', null);
            self::fail('Expected invalid input.');
        } catch (InvalidSignIn $e) {
            self::assertSame(['role' => 'unknown_field'], $e->errors);
        }
        self::assertSame([], $this->limiter->hits);
    }

    /** @return array<string, string> */
    private static function form(string $email = 'ada@example.ng', string $password = self::PASSWORD): array
    {
        return ['email' => $email, 'password' => $password];
    }

    private function addIdentity(string $status): void
    {
        $this->store->identities['id-1'] = [
            'id' => 'id-1',
            'email' => 'ada@example.ng',
            'lookup' => (new EmailAddress('ada@example.ng'))->hash(),
            'full_name' => 'Ada Okafor',
            'phone' => '+2348012345678',
            'password_hash' => $this->hasher->hash(self::PASSWORD),
            'status' => $status,
            'terms' => '2026-10-01',
            'verified_at' => null,
            'account_id' => 'acct-1',
        ];
        $this->hasher->hashes = 0;
    }

    public function testWithTotpOnACorrectPasswordGivesATicketAndNoSession(): void
    {
        $this->mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];

        $result = $this->signIn->signIn(self::form(), ClientContext::ip(self::IP), null);

        self::assertInstanceOf(MfaPending::class, $result);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $result->ticket);
        self::assertSame([], $this->sessionStore->sessions, 'T-18: nothing is signed in before the second step');
    }

    public function testADueSupportResetIsAppliedAfterThePasswordAndSignsInWithoutTheSecondStep(): void
    {
        $this->mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];
        $this->scheduleReset();

        // Before the 24 hours are up the second step is still asked for.
        self::assertInstanceOf(MfaPending::class, $this->signIn->signIn(self::form(), ClientContext::ip(self::IP), null));
        $this->clock->advance('+24 hours');
        // A wrong password never applies it (T-80).
        try {
            $this->signIn->signIn(self::form(password: 'not the password'), ClientContext::ip(self::IP), null);
            self::fail('Expected sign-in to fail.');
        } catch (InvalidCredentials) {
        }
        self::assertArrayHasKey('id-1', $this->mfaStore->totp);

        self::assertSame('id-1', $this->issued(self::form(), self::IP, '', null)->session->identityId);
        self::assertArrayNotHasKey('id-1', $this->mfaStore->totp);
        self::assertNotNull($this->resetStore->resets['r1']['completed_at']);
    }

    public function testACancelledSupportResetLeavesTheSecondStepInPlace(): void
    {
        $this->mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];
        $this->scheduleReset();
        $this->mfaResets->cancelByCustomer('id-1', ClientContext::ip(self::IP));
        $this->clock->advance('+2 days');

        self::assertInstanceOf(MfaPending::class, $this->signIn->signIn(self::form(), ClientContext::ip(self::IP), null));
    }

    private function scheduleReset(): void
    {
        $now = $this->clock->now();
        $this->resetStore->request('r1', 'id-1', 'staff-1', ['sign_in_inbox', 'phone_call'], 'TKT-1', $now);
        $this->resetStore->approve('r1', 'staff-2', hash('sha256', 'token'), $now, $now->modify('+24 hours'));
    }

    public function testAnUnconfirmedTotpSetupDoesNotChangeSignIn(): void
    {
        $this->mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => false, 'last_used_step' => null];

        self::assertSame('id-1', $this->issued(self::form(), self::IP, '', null)->session->identityId);
    }

    public function testSuccessIsAuditedWithWhoAndWhere(): void
    {
        $this->issued(self::form(), self::IP, AuditFixtures::USER_AGENT, null);

        self::assertSame([AuditEventType::SIGN_IN_SUCCEEDED], $this->audit->types());
        $event = $this->audit->events[0];
        self::assertSame(['id-1', 'acct-1', AuditEvent::SUCCESS], [$event->identityId, $event->accountId, $event->outcome]);
        self::assertSame(self::IP, $event->client->ip);
        self::assertSame('Chrome 129 on Windows (desktop)', $event->client->device()->label());
    }

    public function testWrongPasswordIsAuditedAgainstTheAccountAndUnknownEmailWithoutOne(): void
    {
        foreach ([self::form(password: 'wrong passphrase'), self::form('nobody@example.ng')] as $form) {
            try {
                $this->signIn->signIn($form, ClientContext::ip(self::IP), null);
                self::fail('Expected the sign-in to fail.');
            } catch (InvalidCredentials) {
            }
        }

        self::assertSame([AuditEventType::SIGN_IN_FAILED, AuditEventType::SIGN_IN_FAILED], $this->audit->types());
        self::assertSame(['id-1', ['reason' => 'wrong_password']], [$this->audit->events[0]->identityId, $this->audit->events[0]->details]);
        self::assertSame([null, ['reason' => 'unknown_account']], [$this->audit->events[1]->identityId, $this->audit->events[1]->details]);
    }

    public function testThePasswordStepOfATotpSignInIsAuditedAsMfaRequired(): void
    {
        $this->mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];

        $this->signIn->signIn(self::form(), ClientContext::ip(self::IP), null);

        self::assertSame([AuditEventType::SIGN_IN_MFA_REQUIRED], $this->audit->types());
    }

    public function testAnAuditOutageNeverBlocksSignIn(): void
    {
        $this->audit->fail = true;

        self::assertSame('id-1', $this->issued(self::form(), self::IP, '', null)->session->identityId);
    }

    public function testANewDeviceGetsTheNewDeviceEmailAndAKnownOneTheNormalOne(): void
    {
        $device = str_repeat('d', 43);
        $client = AuditFixtures::client();
        $this->signIn->signIn(self::form(), $client, null, $device);
        $this->signIn->signIn(self::form(), $client, null, $device);
        $this->signIn->signIn(self::form(), $client, null, null);

        self::assertSame(
            [EmailTemplates::NEW_DEVICE_ALERT, EmailTemplates::SIGN_IN_ALERT, EmailTemplates::NEW_DEVICE_ALERT],
            array_column($this->alertOutbox->queued, 'template'),
            'one email per sign-in; no cookie always counts as new',
        );
        self::assertSame([
            'name' => 'Ada Okafor',
            'device' => 'Chrome 129 on Windows (desktop)',
            'location' => 'Lagos, Nigeria',
            'ip' => '198.51.100.7',
            'time' => '2026-10-26T09:00:00Z',
        ], $this->alertOutbox->queued[0]['parameters']);
        self::assertSame('ada@example.ng', $this->alertOutbox->queued[0]['to']);
    }

    public function testAlertsAreCappedPerHour(): void
    {
        for ($i = 0; $i < SignInAlerts::SIGN_IN_ALERTS_PER_HOUR + 3; $i++) {
            $this->signIn->signIn(self::form(), AuditFixtures::client(), null, str_repeat('d', 43));
        }

        self::assertCount(SignInAlerts::SIGN_IN_ALERTS_PER_HOUR, $this->alertOutbox->queued, 'T-54');
    }

    public function testFailedPasswordsSendNoSignInEmail(): void
    {
        try {
            $this->signIn->signIn(self::form(password: 'wrong passphrase'), AuditFixtures::client(), null, null);
        } catch (InvalidCredentials) {
        }

        self::assertSame([], $this->alertOutbox->queued);
    }

    /** @param array<array-key, mixed> $form */
    private function issued(array $form, string $ip, string $userAgent, ?string $previous): IssuedSession
    {
        $result = $this->signIn->signIn($form, ClientContext::from($ip, $userAgent, null, null, null, ''), $previous);
        self::assertInstanceOf(IssuedSession::class, $result);

        return $result;
    }
}
