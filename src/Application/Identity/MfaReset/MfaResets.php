<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\MfaReset;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\MfaResetStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\EmailChange\ConfirmEmailChange;
use PaxofiCloud\Application\Identity\Registration\RegisterCustomer;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Support-led two-step recovery (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35, T-16, T-76 to T-80).
 *
 * One member of staff requests it and a different one approves it (T-81, 22 Dec 2026); nothing is sent
 * and no clock runs until then, and an unapproved request lapses after a day. From approval it waits at
 * least 24 hours; the customer is emailed a cancel link at approval and can cancel from it or from the
 * Security page; staff can cancel too. It is applied only by the customer's
 * next password sign-in after the wait (`completeAtSignIn`), so it never creates a session by itself.
 */
final readonly class MfaResets
{
    public const int DELAY_SECONDS = 86400;
    /** T-81: a request nobody approved within this long lapses. */
    public const int APPROVAL_WINDOW_SECONDS = 86400;
    public const int SCHEDULES_PER_HOUR = 10;
    public const int CANCEL_LINKS_PER_IP = 20;
    public const int LIST_DAYS = 30;
    public const array CHECKS = ['sign_in_inbox', 'recent_payment', 'domain_names', 'phone_call', 'id_document'];
    public const int MIN_CHECKS = 2;
    public const string CANCELLED_CHANGE = 'mfa_reset_cancelled';
    public const string COMPLETED_CHANGE = 'mfa_reset_completed';
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['checks', 'code', 'email', 'reference'];

    /** @param \Closure(string, string, ClientContext): bool $verifyStaffCode */
    public function __construct(
        private MfaResetStore $store,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private StaffAuthorizer $authorizer,
        private \Closure $verifyStaffCode,
        private EmailOutbox $outbox,
        private Sessions $sessions,
        private SignInAlerts $alerts,
        private AuditTrail $audit,
    ) {
    }

    /**
     * Staff: request a reset (T-76, T-77, T-78). Nothing reaches the customer until another member approves it.
     *
     * @param array<array-key, mixed> $input email, checks, reference, code
     * @return array{id: string}
     * @throws MfaResetRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function schedule(string $staffId, ClientContext $client, array $input): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerMfaReset, $client);
        $this->limit('staff:mfa_reset:' . $staffId, self::SCHEDULES_PER_HOUR, 3600);
        $this->limit('staff:mfa_reset_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);

        // The shape first, so a malformed request never spends a recovery code.
        [$email, $checks, $reference, $errors] = self::parse($input);
        if ($errors !== []) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::INVALID, $errors));
        }
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyStaffCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::STEP_UP));
        }

        $now = $this->clock->now();
        $cutoff = $now->modify('-' . self::APPROVAL_WINDOW_SECONDS . ' seconds');
        $id = bin2hex(random_bytes(16));
        $refusal = $this->transactions->transaction(function () use ($email, $checks, $reference, $staffId, $id, $now, $cutoff): ?string {
            $customer = $this->store->customerWithMfaForUpdate($email->hash());
            if ($customer === null) {
                return MfaResetRefused::NOT_FOUND;
            }
            if ($this->store->hasOpenReset($customer['id'], $cutoff)) {
                return MfaResetRefused::PENDING;
            }
            $this->store->request($id, $customer['id'], $staffId, $checks, $reference, $now);

            return null;
        });
        if ($refusal !== null) {
            throw $this->refused($staffId, $client, new MfaResetRefused($refusal));
        }

        // No subject: the customer has not been told, so this is not in their Recent activity.
        $this->audit->record(AuditEventType::MFA_RESET_REQUESTED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'reset' => $id,
            // Audit details are short lower-case codes: checks joined with dots, the reference lower-cased.
            'checks' => implode('.', $checks),
            'reference' => strtolower($reference),
        ]);

        return ['id' => $id];
    }

    /**
     * Staff: approve another member's request (T-81). Starts the 24 hours and emails the customer the cancel link.
     *
     * @param array<array-key, mixed> $input id, code
     * @return array{id: string, effective_at: \DateTimeImmutable}
     * @throws MfaResetRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function approve(string $staffId, ClientContext $client, array $input): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerMfaReset, $client);
        $this->limit('staff:mfa_reset:' . $staffId, self::SCHEDULES_PER_HOUR, 3600);
        $this->limit('staff:mfa_reset_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        $id = self::resetId($input);
        if ($id === null) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::INVALID));
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyStaffCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::STEP_UP));
        }

        $now = $this->clock->now();
        $effectiveAt = $now->modify('+' . self::DELAY_SECONDS . ' seconds');
        $cutoff = $now->modify('-' . self::APPROVAL_WINDOW_SECONDS . ' seconds');
        $token = RegisterCustomer::newToken();
        $result = $this->transactions->transaction(function () use ($id, $staffId, $token, $now, $effectiveAt, $cutoff): array|string {
            $reset = $this->store->awaitingApprovalForUpdate($id, $cutoff);
            if ($reset === null) {
                return MfaResetRefused::NO_OPEN_RESET;
            }
            if (hash_equals($reset['staff_id'], $staffId)) {
                return MfaResetRefused::SAME_PERSON;
            }
            $this->store->approve($id, $staffId, hash('sha256', $token), $now, $effectiveAt);
            $this->outbox->enqueue(new EmailAddress($reset['email']), EmailTemplates::MFA_RESET_SCHEDULED, [
                'name' => $reset['full_name'],
                'token' => $token,
                'effective_at' => $effectiveAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            ]);

            return $reset;
        });
        if (is_string($result)) {
            throw $this->refused($staffId, $client, new MfaResetRefused($result));
        }

        $this->audit->record(AuditEventType::MFA_RESET_SCHEDULED, AuditEvent::SUCCESS, $client, $result['identity_id'], $result['account_id'], [
            'actor' => $staffId,
            'requested_by' => $result['staff_id'],
            'reset' => $id,
        ]);

        return ['id' => $id, 'effective_at' => $effectiveAt];
    }

    /**
     * Staff: cancel an open reset (fresh code).
     *
     * @param array<array-key, mixed> $input id, code
     * @throws MfaResetRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function cancelByStaff(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CustomerMfaReset, $client);
        $this->limit('staff:mfa_reset_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        $id = self::resetId($input);
        if ($id === null) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::INVALID));
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyStaffCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::STEP_UP));
        }
        $now = $this->clock->now();
        $reset = $this->transactions->transaction(fn (): ?array => $this->store->cancelById($id, 'staff:' . $staffId, $now));
        if ($reset === null) {
            throw $this->refused($staffId, $client, new MfaResetRefused(MfaResetRefused::NO_OPEN_RESET));
        }
        if (!$reset['approved']) {
            // T-81: a request nobody approved never reached the customer, so neither does its cancellation.
            $this->audit->record(AuditEventType::MFA_RESET_CANCELLED, AuditEvent::SUCCESS, $client, details: ['reset' => $reset['id'], 'by' => 'staff', 'actor' => $staffId]);

            return;
        }
        $this->cancelled($reset['identity_id'], $reset['id'], $client, ['by' => 'staff', 'actor' => $staffId]);
    }

    /**
     * Staff: resets of the last 30 days, with the address masked.
     *
     * @return list<array{id: string, email: string, staff_id: string, approved_by: ?string, checks: list<string>, reference: string, created_at: string, effective_at: ?string, state: string, mine: bool}>
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function recent(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerMfaReset, $client);
        $now = $this->clock->now();
        $cutoff = $now->modify('-' . self::APPROVAL_WINDOW_SECONDS . ' seconds');
        $out = [];
        foreach ($this->store->recent($now->modify('-' . self::LIST_DAYS . ' days')) as $row) {
            $state = match (true) {
                $row['completed_at'] !== null => 'done',
                $row['cancelled_at'] !== null => 'cancelled',
                $row['approved_at'] !== null => 'pending',
                $row['created_at'] > $cutoff => 'awaiting_approval',
                default => 'lapsed',
            };
            $out[] = [
                'id' => $row['id'],
                'email' => ConfirmEmailChange::masked($row['email']),
                'staff_id' => $row['staff_id'],
                'approved_by' => $row['approved_by'],
                'checks' => $row['checks'],
                'reference' => $row['reference'],
                'created_at' => $row['created_at']->format(\DateTimeInterface::ATOM),
                'effective_at' => $row['effective_at']?->format(\DateTimeInterface::ATOM),
                'state' => $state,
                // T-81: the requester cannot approve, so the console hides Approve on their own rows.
                'mine' => hash_equals($row['staff_id'], $staffId),
            ];
        }

        return $out;
    }

    /**
     * The customer's cancel link (T-79): public, one answer for every unusable link.
     *
     * @param array<array-key, mixed> $input token
     * @throws MfaResetRefused
     */
    public function cancelByLink(array $input, ClientContext $client): void
    {
        $token = $input['token'] ?? null;
        if (array_keys($input) !== ['token'] || !is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            throw new MfaResetRefused(MfaResetRefused::LINK_INVALID);
        }
        $this->limit('mfa_reset_cancel:ip:' . hash('sha256', $client->ip), self::CANCEL_LINKS_PER_IP, 3600);
        $now = $this->clock->now();
        $reset = $this->transactions->transaction(fn (): ?array => $this->store->cancelByToken(hash('sha256', $token), $now));
        if ($reset === null) {
            throw new MfaResetRefused(MfaResetRefused::LINK_INVALID);
        }
        $this->cancelled($reset['identity_id'], $reset['id'], $client, ['by' => 'customer']);
    }

    /**
     * A signed-in customer cancels from the Security page; signing in already needed two-step.
     *
     * @throws MfaResetRefused
     */
    public function cancelByCustomer(string $identityId, ClientContext $client): void
    {
        $now = $this->clock->now();
        $id = $this->transactions->transaction(fn (): ?string => $this->store->cancelForIdentity($identityId, 'customer', $now));
        if ($id === null) {
            throw new MfaResetRefused(MfaResetRefused::NO_OPEN_RESET);
        }
        $this->cancelled($identityId, $id, $client, ['by' => 'customer']);
    }

    /** For the Security page: when an open reset takes effect, if there is one. */
    public function pendingUntil(string $identityId): ?\DateTimeImmutable
    {
        return $this->store->openResetEffectiveAt($identityId);
    }

    /**
     * T-80: called by sign-in once the password is right and before the two-step check. Applies a due,
     * uncancelled reset and returns true; otherwise changes nothing and returns false.
     */
    public function completeAtSignIn(string $identityId, string $accountId, ClientContext $client): bool
    {
        $now = $this->clock->now();
        $id = $this->transactions->transaction(fn (): ?string => $this->store->completeDue($identityId, $now));
        if ($id === null) {
            return false;
        }
        $ended = $this->sessions->revokeAll($identityId);
        $this->audit->record(AuditEventType::MFA_RESET_COMPLETED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['reset' => $id, 'sessions_ended' => $ended]);
        $this->alerts->securityChanged($identityId, $client, self::COMPLETED_CHANGE);

        return true;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{EmailAddress, list<string>, string, array<string, string>}
     */
    private static function parse(array $input): array
    {
        $errors = [];
        $keys = array_keys($input);
        sort($keys);
        foreach (array_diff($keys, self::FIELDS) as $unknown) {
            $errors[(string) $unknown] = 'unknown_field';
        }
        $email = null;
        $raw = $input['email'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            $errors['email'] = 'required';
        } else {
            try {
                $email = new EmailAddress(trim($raw));
            } catch (\InvalidArgumentException) {
                $errors['email'] = 'invalid';
            }
        }
        $checks = [];
        $rawChecks = $input['checks'] ?? null;
        if (!is_array($rawChecks) || !array_is_list($rawChecks)) {
            $errors['checks'] = 'required';
        } else {
            foreach ($rawChecks as $check) {
                if (!is_string($check) || !in_array($check, self::CHECKS, true)) {
                    $errors['checks'] = 'invalid';
                    break;
                }
                $checks[$check] = true;
            }
            if (!isset($errors['checks']) && count($checks) < self::MIN_CHECKS) {
                $errors['checks'] = 'too_few';
            }
        }
        $reference = $input['reference'] ?? null;
        if (!is_string($reference) || preg_match('/^[A-Za-z0-9-]{1,32}$/D', $reference) !== 1) {
            $errors['reference'] = is_string($reference) && $reference !== '' ? 'invalid' : 'required';
            $reference = '';
        }
        if (!is_string($input['code'] ?? null) || $input['code'] === '') {
            $errors['code'] = 'required';
        }
        $ordered = array_values(array_filter(self::CHECKS, static fn (string $c): bool => isset($checks[$c])));

        return [$email ?? new EmailAddress('invalid@invalid.invalid'), $ordered, $reference, $errors];
    }

    /** @param array<array-key, mixed> $input exactly {id, code} with a reset id */
    private static function resetId(array $input): ?string
    {
        $keys = array_keys($input);
        sort($keys);
        $id = $input['id'] ?? null;

        return $keys === ['code', 'id'] && is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1 ? $id : null;
    }

    /** @param array<string, string> $details */
    private function cancelled(string $identityId, string $resetId, ClientContext $client, array $details): void
    {
        $this->audit->record(AuditEventType::MFA_RESET_CANCELLED, AuditEvent::SUCCESS, $client, $identityId, null, ['reset' => $resetId] + $details);
        $this->alerts->securityChanged($identityId, $client, self::CANCELLED_CHANGE);
    }

    private function refused(string $staffId, ClientContext $client, MfaResetRefused $e): MfaResetRefused
    {
        $this->audit->record(AuditEventType::MFA_RESET_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => $e->reason]);

        return $e;
    }

    private function limit(string $key, int $limit, int $window): void
    {
        $retry = $this->limiter->hit($key, $limit, $window);
        if ($retry > 0) {
            throw new MfaResetRefused(MfaResetRefused::THROTTLED, retryAfterSeconds: $retry);
        }
    }
}
