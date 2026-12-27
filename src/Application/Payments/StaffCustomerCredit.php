<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\CustomerCreditStore;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * A customer's credit for staff (THREAT-MODEL-PAYMENTS.md TF-10, TF-11,
 * PT-93): find it, see the top-ups that can go back, and put the credit on
 * hold when a bank takes a payment back. All of it needs
 * `billing.refund.issue`; a hold and its lifting also need a note and the
 * member's own fresh code, and the member who placed a hold cannot lift it.
 * Billing and the staff managers are told of both.
 */
final readonly class StaffCustomerCredit
{
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const int WRITES_PER_HOUR = 20;
    private const int SEARCHES_PER_HOUR = 120;
    private const int ACCOUNTS = 5;
    private const int TOP_UPS = 50;
    private const array FIELDS = ['account_id', 'code', 'note'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code or passkey token, client (§6.28, §6.29) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private CustomerCreditStore $credit,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input search
     * @return list<array<string, mixed>>
     * @throws CreditHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function search(string $staffId, ClientContext $client, array $input): array
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $text = is_string($input['search'] ?? null) ? trim($input['search']) : '';
        if (array_keys($input) !== ['search'] || preg_match('/^[^\p{Cc}]{3,254}$/Du', $text) !== 1) {
            throw new CreditHoldRefused(CreditHoldRefused::INVALID);
        }
        $this->limit('staff:credit_search:' . $staffId, self::SEARCHES_PER_HOUR, 3600);
        $found = $this->credit->find($text, self::ACCOUNTS, self::TOP_UPS);
        // Who looked at which account; never what was typed.
        foreach ($found as $row) {
            $this->audit->record(AuditEventType::CREDIT_VIEWED, AuditEvent::SUCCESS, $client, accountId: $row['account_id'], details: ['actor' => $staffId]);
        }
        if ($found === []) {
            $this->audit->record(AuditEventType::CREDIT_VIEWED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => 'not_found']);
        }

        return array_map(static function (array $row) use ($staffId): array {
            if ($row['hold'] !== null) {
                $row['hold']['mine'] = $row['hold']['held_by'] === $staffId;
                unset($row['hold']['held_by']);
            }

            return $row;
        }, $found);
    }

    /**
     * @param array<array-key, mixed> $input account_id, note, code
     * @throws CreditHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function hold(string $staffId, ClientContext $client, array $input): void
    {
        [$account, $note] = $this->checked($staffId, $client, $input);
        $holdId = bin2hex(random_bytes(16));
        try {
            $this->credit->hold($holdId, $account, $staffId, $note, $this->clock->now());
        } catch (CreditHoldRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $account);
        }
        $this->done(AuditEventType::CREDIT_HELD, 'held', $staffId, $client, $account, $holdId);
    }

    /**
     * @param array<array-key, mixed> $input account_id, note, code
     * @throws CreditHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function lift(string $staffId, ClientContext $client, array $input): void
    {
        [$account, $note] = $this->checked($staffId, $client, $input);
        try {
            $holdId = $this->credit->lift($account, $staffId, $note, $this->clock->now());
        } catch (CreditHoldRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $account);
        }
        $this->done(AuditEventType::CREDIT_HOLD_LIFTED, 'lifted', $staffId, $client, $account, $holdId);
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{0: string, 1: string} the account and the note
     */
    private function checked(string $staffId, ClientContext $client, array $input): array
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $this->limit('staff:credit_hold:' . $staffId, self::WRITES_PER_HOUR, 3600);
        $this->limit('staff:credit_hold_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        // The shape first, so a malformed request never spends a recovery code.
        $keys = array_keys($input);
        sort($keys);
        $account = $input['account_id'] ?? null;
        $note = is_string($input['note'] ?? null) ? Refunds::note($input['note']) : null;
        if ($keys !== self::FIELDS || !is_string($account) || preg_match('/^[a-f0-9]{32}$/D', $account) !== 1 || !is_string($note)) {
            throw $this->refused($staffId, $client, CreditHoldRefused::INVALID, null);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, CreditHoldRefused::STEP_UP, null);
        }

        return [$account, $note];
    }

    private function limit(string $key, int $times, int $seconds): void
    {
        $retry = $this->limiter->hit($key, $times, $seconds);
        if ($retry > 0) {
            throw new CreditHoldRefused(CreditHoldRefused::THROTTLED, $retry);
        }
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $accountId): CreditHoldRefused
    {
        $this->audit->record(
            AuditEventType::CREDIT_HOLD_REFUSED,
            AuditEvent::FAILURE,
            $client,
            accountId: $reason === CreditHoldRefused::NOT_FOUND ? null : $accountId,
            details: ['actor' => $staffId, 'reason' => $reason],
        );

        return new CreditHoldRefused($reason);
    }

    /** The note stays in the hold's own row and on the staff page: it is in neither the audit record nor the email. */
    private function done(string $type, string $event, string $staffId, ClientContext $client, string $accountId, string $holdId): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, accountId: $accountId, details: ['actor' => $staffId, 'hold' => $holdId]);
        try {
            $roles = array_values(array_filter(
                StaffRole::cases(),
                static fn (StaffRole $r): bool => $r === StaffRole::Billing || in_array(Permission::StaffManage, $r->permissions(), true),
            ));
            $members = $this->staff->activeHoldersOf($roles);
            $actor = '';
            foreach ($members as $member) {
                $actor = $member['id'] === $staffId ? $member['full_name'] : $actor;
            }
            foreach ($members as $member) {
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_CREDIT_HOLD, [
                    'name' => $member['full_name'],
                    'event' => $event,
                    'account' => $accountId,
                    'actor_name' => $actor,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('payments.credit_hold_notice_failed', ['hold' => $holdId, 'error' => $e::class]);
        }
    }
}
