<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Identity\EmailChange\ConfirmEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\RequestEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\RevertEmailChange;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Session\Sessions;

/** One customer, the three email-change services and everything they write to (threat model §6.34). */
final class EmailChangeHarness
{
    public const string PASSWORD = 'correct horse battery';

    public InMemoryIdentityStore $identities;
    public InMemoryEmailChangeStore $store;
    public RecordingOutbox $outbox;
    public ScriptedRateLimiter $limiter;
    public MutableClock $clock;
    public InMemoryAuditLog $audit;
    public InMemoryMfaStore $mfa;
    public InMemorySessionStore $sessionStore;
    public Sessions $sessions;
    public CountingPasswordHasher $hasher;
    public RequestEmailChange $requests;
    public ConfirmEmailChange $confirmations;
    public RevertEmailChange $reverts;

    public function __construct()
    {
        $this->identities = new InMemoryIdentityStore();
        $this->store = new InMemoryEmailChangeStore($this->identities);
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20 09:00:00 UTC'));
        $this->audit = new InMemoryAuditLog();
        $this->mfa = new InMemoryMfaStore();
        $this->sessionStore = new InMemorySessionStore();
        $this->sessions = new Sessions($this->sessionStore, $this->clock);
        $this->hasher = new CountingPasswordHasher();
        $trail = AuditFixtures::trail($this->audit);
        $alerts = AuditFixtures::alerts($this->identities, $this->outbox);
        $stepUp = new MfaSettings($this->mfa, $this->identities, $this->hasher, new ScriptedRateLimiter(), $this->clock, MfaFixtures::crypto(), $trail, $alerts);

        $this->requests = new RequestEmailChange($this->store, $this->outbox, new ImmediateTransactions(), $this->limiter, $this->clock, $stepUp, $alerts, $trail);
        $this->confirmations = new ConfirmEmailChange($this->store, $this->outbox, new ImmediateTransactions(), $this->limiter, $this->clock, $trail);
        $this->reverts = new RevertEmailChange($this->store, $this->hasher, new ImmediateTransactions(), $this->limiter, $this->clock, $this->sessions, $alerts, $trail);

        $this->add('id-1', 'ada@example.ng', 'Ada Okafor');
        $this->store->owners['acct-id-1'] = 'id-1';
    }

    public function add(string $id, string $email, string $name, string $status = 'active'): void
    {
        $this->identities->identities[$id] = [
            'id' => $id,
            'email' => $email,
            'lookup' => (new EmailAddress($email))->hash(),
            'full_name' => $name,
            'phone' => '+2348012345678',
            'password_hash' => $this->hasher->hash(self::PASSWORD),
            'status' => $status,
            'terms' => '2026-10-01',
            'verified_at' => $status === 'active' ? new \DateTimeImmutable('2026-11-01 09:00:00 UTC') : null,
            'account_id' => 'acct-' . $id,
        ];
    }

    /** Asks for the change and returns the token mailed to the new address, or null when none was sent. */
    public function ask(string $newEmail, string $identityId = 'id-1'): ?string
    {
        $before = count($this->outbox->queued);
        $this->requests->request($identityId, ['email' => $newEmail, 'password' => self::PASSWORD], AuditFixtures::client());
        foreach (array_slice($this->outbox->queued, $before) as $mail) {
            if ($mail['template'] === 'email-change-confirm') {
                return $mail['parameters']['token'];
            }
        }

        return null;
    }

    /** Asks, confirms and returns the undo token mailed to the old address. */
    public function change(string $newEmail): string
    {
        $token = $this->ask($newEmail) ?? throw new \LogicException('No confirmation link was sent.');
        $this->confirmations->confirm(['token' => $token], AuditFixtures::client());

        return $this->lastMail('email-changed')['parameters']['token'];
    }

    /** @return array{to: string, template: string, parameters: array<string, string>} */
    public function lastMail(string $template): array
    {
        foreach (array_reverse($this->outbox->queued) as $mail) {
            if ($mail['template'] === $template) {
                return $mail;
            }
        }

        throw new \LogicException('No ' . $template . ' email was queued.');
    }

    /** @return list<string> */
    public function templates(): array
    {
        return array_column($this->outbox->queued, 'template');
    }

    public function email(string $identityId = 'id-1'): string
    {
        return $this->identities->identities[$identityId]['email'];
    }
}
