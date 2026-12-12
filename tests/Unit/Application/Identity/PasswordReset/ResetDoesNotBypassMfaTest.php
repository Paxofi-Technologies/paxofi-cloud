<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\PasswordReset;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\PasswordRehashPolicy;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Mfa\CompleteMfaSignIn;
use PaxofiCloud\Application\Identity\Mfa\MfaPending;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\PasswordReset\RequestPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\ResetPassword;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\SignIn;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemoryMfaChallengeStore;
use PaxofiCloud\Tests\Support\InMemoryMfaStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\InMemorySignInThrottle;
use PaxofiCloud\Tests\Support\MfaFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedBreachCheck;
use PaxofiCloud\Tests\Support\ScriptedHumanVerification;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Threat model D-8, T-27 (ResetDoesNotBypassMfaTest). */
final class ResetDoesNotBypassMfaTest extends TestCase
{
    public function testAfterAResetTheNewPasswordStillNeedsTheSecondStep(): void
    {
        $store = new InMemoryIdentityStore();
        RequestPasswordResetTest::addIdentity($store, 'id-1', 'ada@example.ng', 'active');
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-12 09:00:00 UTC'));
        $hasher = new CountingPasswordHasher();
        $sessionStore = new InMemorySessionStore();
        $sessions = new Sessions($sessionStore, $clock);
        $mfaStore = new InMemoryMfaStore();
        $mfaStore->totp['id-1'] = ['secret_envelope' => 'v1.x.y', 'confirmed' => true, 'last_used_step' => null];
        $outbox = new RecordingOutbox();
        $client = ClientContext::ip('198.51.100.7');

        (new RequestPasswordReset($store, $outbox, new ImmediateTransactions(), new ScriptedRateLimiter(), $clock, new ChallengeGate(new ScriptedHumanVerification()), AuditFixtures::trail()))
            ->request(['email' => 'ada@example.ng'], $client);
        (new ResetPassword($store, $hasher, new ScriptedBreachCheck(), new ImmediateTransactions(), new ScriptedRateLimiter(), $clock, $sessions, AuditFixtures::alerts($store), AuditFixtures::trail()))
            ->reset(['token' => $outbox->queued[0]['parameters']['token'], 'password' => 'A brand new passphrase'], $client);

        self::assertSame([], $sessionStore->sessions, 'the reset itself signs nobody in');
        self::assertSame(true, $mfaStore->totp('id-1')['confirmed'] ?? null, 'the authenticator stays on');

        $neverRehash = new class implements PasswordRehashPolicy {
            public function needsRehash(string $hash): bool
            {
                return false;
            }
        };
        $signIn = new SignIn(
            $store,
            $hasher,
            $neverRehash,
            new ScriptedRateLimiter(),
            new InMemorySignInThrottle(),
            $sessions,
            new RecordingLogger(),
            new ChallengeGate(new ScriptedHumanVerification()),
            new MfaSettings($mfaStore, $store, $hasher, new ScriptedRateLimiter(), $clock, MfaFixtures::crypto(), AuditFixtures::trail(), AuditFixtures::alerts()),
            new CompleteMfaSignIn(new InMemoryMfaChallengeStore(), $mfaStore, $store, $sessions, $clock, new RecordingLogger(), MfaFixtures::crypto(), AuditFixtures::trail(), AuditFixtures::alerts()),
            AuditFixtures::trail(),
            AuditFixtures::alerts($store),
        );

        $result = $signIn->signIn(['email' => 'ada@example.ng', 'password' => 'A brand new passphrase'], $client, null);

        self::assertInstanceOf(MfaPending::class, $result, 'D-8: the new password alone does not sign in');
        self::assertSame([], $sessionStore->sessions);
    }
}
