<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\ManualCredits;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ManualCreditStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\Refunds;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Manual bank credit (THREAT-MODEL-PAYMENTS.md §22): money a customer paid by
 * hand into a Paxofi bank account becomes account credit only when a second
 * member of staff has found it in our own bank statement. Taking it back
 * needs two people as well. Every action needs the member's own fresh code.
 *
 * @phpstan-import-type ManualCreditRow from ManualCreditStore
 */
final readonly class ManualBankCredits
{
    /** MC-1: ₦100 to ₦5,000,000, in kobo. */
    public const int MIN_MINOR = 10_000;
    public const int MAX_MINOR = 500_000_000;
    /** MC-4: the money arrived at most this many days ago. */
    public const int MAX_AGE_DAYS = 90;
    public const array REASONS = ['recorded_in_error', 'returned_to_customer', 'bank_recalled'];
    public const string STAGE_CREDIT = 'credit';
    public const string STAGE_REVERSAL = 'reversal';
    /** Bank dates are Nigerian dates. */
    private const string BANK_TIME_ZONE = 'Africa/Lagos';
    /** An approver may clear a short queue in one sitting; the hourly limit still bounds guessing. */
    private const int STEP_UP_ATTEMPTS = 10;
    private const int STEP_UP_WINDOW = 900;
    private const int WRITES_PER_HOUR = 20;
    private const int READS_PER_HOUR = 120;
    private const int LIST = 50;
    private const array REQUEST_FIELDS = ['account_id', 'amount_minor', 'code', 'note', 'received_on', 'receiving_last4', 'reference', 'sender_name'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code or passkey token, client (§6.28, §6.29) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private ManualCreditStore $store,
        private SwitchReader $switches,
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
     * Everything waiting and the newest, for members with
     * `billing.refund.issue`. Staff IDs are replaced by whether the stage is
     * the reader's own.
     *
     * @return array{enabled: bool, credits: list<array<string, mixed>>}
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function list(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $this->limit('staff:manual_credit_read:' . $staffId, self::READS_PER_HOUR, 3600);

        return [
            'enabled' => $this->switches->isOn(OperatingSwitch::ManualBankCredit),
            'credits' => array_map(static function (array $row) use ($staffId): array {
                $row['mine'] = $row['requested_by'] === $staffId;
                $row['reversal_mine'] = $row['reversal_requested_by'] === $staffId;
                unset($row['requested_by'], $row['reversal_requested_by']);

                return $row;
            }, $this->store->recent(self::LIST)),
        ];
    }

    /**
     * MC-1 to MC-5: a member asks for a credit.
     *
     * @param array<array-key, mixed> $input
     * @return array{id: string, number: string}
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function request(string $staffId, ClientContext $client, array $input): array
    {
        $this->prepare($staffId, $client, Permission::RefundIssue);
        $now = $this->clock->now();
        $credit = $this->parsed($staffId, $input, $now) ?? throw $this->refused($staffId, $client, ManualCreditRefused::INVALID);
        $this->code($staffId, $client, $input['code']);
        $this->switchedOn($staffId, $client);
        $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->request($credit), $credit->accountId);
        $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REQUESTED, 'requested', $staffId, $client, $done);

        return ['id' => $done->id, 'number' => $done->number];
    }

    /**
     * MC-2, MC-3, MC-7, MC-8: another member approves the stage that waits.
     *
     * @param array<array-key, mixed> $input id, stage, note, code, and for a credit statement_checked
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function approve(string $staffId, ClientContext $client, array $input): string
    {
        $this->prepare($staffId, $client, Permission::RefundApprove);
        $stage = $input['stage'] ?? null;
        $credit = $stage === self::STAGE_CREDIT;
        [$id, $note] = $this->decision($staffId, $client, $input, $credit ? ['code', 'id', 'note', 'stage', 'statement_checked'] : ['code', 'id', 'note', 'stage']);
        // MC-3: the approver says they found the money in our own statement.
        if ($credit && ($input['statement_checked'] ?? null) !== true) {
            throw $this->refused($staffId, $client, ManualCreditRefused::INVALID);
        }
        $this->code($staffId, $client, $input['code']);
        $now = $this->clock->now();
        if ($credit) {
            $this->switchedOn($staffId, $client);
            $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->approve($id, $staffId, $note, self::newId(), $now));
            $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_APPROVED, 'approved', $staffId, $client, $done);
            $this->tellOwner('added', $done);

            return 'credited';
        }
        $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->approveReversal($id, $staffId, self::newId(), $now));
        $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REVERSED, 'reversed', $staffId, $client, $done);
        $this->tellOwner('taken_back', $done);

        return 'reversed';
    }

    /**
     * Another member turns down the stage that waits.
     *
     * @param array<array-key, mixed> $input id, stage, note, code
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function reject(string $staffId, ClientContext $client, array $input): string
    {
        $this->prepare($staffId, $client, Permission::RefundApprove);
        [$id, $note] = $this->decision($staffId, $client, $input, ['code', 'id', 'note', 'stage']);
        $this->code($staffId, $client, $input['code']);
        $now = $this->clock->now();
        if ($input['stage'] === self::STAGE_CREDIT) {
            $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->reject($id, $staffId, $note, $now));
            $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REJECTED, 'rejected', $staffId, $client, $done);

            return 'rejected';
        }
        $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->dropReversal($id, $staffId, false, $now));
        $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REVERSAL_REJECTED, 'reversal_rejected', $staffId, $client, $done);

        return 'credited';
    }

    /**
     * MC-8: the member who asked withdraws their own request.
     *
     * @param array<array-key, mixed> $input id, stage, code
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function cancel(string $staffId, ClientContext $client, array $input): string
    {
        $this->prepare($staffId, $client, Permission::RefundIssue);
        $keys = array_keys($input);
        sort($keys);
        $id = $input['id'] ?? null;
        $stage = $input['stage'] ?? null;
        if ($keys !== ['code', 'id', 'stage'] || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !in_array($stage, [self::STAGE_CREDIT, self::STAGE_REVERSAL], true)) {
            throw $this->refused($staffId, $client, ManualCreditRefused::INVALID);
        }
        $this->code($staffId, $client, $input['code']);
        $now = $this->clock->now();
        if ($stage === self::STAGE_CREDIT) {
            $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->cancel($id, $staffId, $now));
            $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_CANCELLED, 'cancelled', $staffId, $client, $done);

            return 'cancelled';
        }
        $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->dropReversal($id, $staffId, true, $now));
        $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REVERSAL_CANCELLED, 'reversal_cancelled', $staffId, $client, $done);

        return 'credited';
    }

    /**
     * MC-7: a member asks to take a credited amount back. Works with the switch off.
     *
     * @param array<array-key, mixed> $input id, reason, note, code
     * @throws ManualCreditRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function reverse(string $staffId, ClientContext $client, array $input): void
    {
        $this->prepare($staffId, $client, Permission::RefundIssue);
        $keys = array_keys($input);
        sort($keys);
        $id = $input['id'] ?? null;
        $reason = $input['reason'] ?? null;
        $note = is_string($input['note'] ?? null) ? Refunds::note($input['note']) : null;
        if ($keys !== ['code', 'id', 'note', 'reason'] || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1
            || !is_string($reason) || !in_array($reason, self::REASONS, true) || !is_string($note)) {
            throw $this->refused($staffId, $client, ManualCreditRefused::INVALID);
        }
        $this->code($staffId, $client, $input['code']);
        $done = $this->attempt($staffId, $client, fn (): ManualCreditChange => $this->store->requestReversal($id, $staffId, $reason, $note, $this->clock->now()));
        $this->finish(AuditEventType::PAYMENT_MANUAL_CREDIT_REVERSAL_REQUESTED, 'reversal_requested', $staffId, $client, $done, ['reason' => $reason]);
    }

    /**
     * The request's shape, without the code. Null when anything is wrong.
     *
     * @param array<array-key, mixed> $input
     */
    private function parsed(string $staffId, array $input, \DateTimeImmutable $now): ?NewManualCredit
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== self::REQUEST_FIELDS) {
            return null;
        }
        $account = $input['account_id'];
        $amount = $input['amount_minor'];
        $last4 = $input['receiving_last4'];
        $note = is_string($input['note']) ? Refunds::note($input['note']) : null;
        $reference = is_string($input['reference']) ? self::reference($input['reference']) : null;
        $sender = is_string($input['sender_name']) ? self::senderName($input['sender_name']) : null;
        $received = is_string($input['received_on']) ? self::receivedOn($input['received_on'], $now) : null;
        if (!is_string($account) || preg_match('/^[a-f0-9]{32}$/D', $account) !== 1
            || !is_int($amount) || $amount < self::MIN_MINOR || $amount > self::MAX_MINOR
            || !is_string($last4) || preg_match('/^[0-9]{4}$/D', $last4) !== 1
            || !is_string($note) || $reference === null || $sender === null || $received === null) {
            return null;
        }

        return new NewManualCredit(self::newId(), $account, new Money($amount, Currency::NGN), $received, $reference, $sender, $last4, $note, $staffId, $now);
    }

    /** MC-5: capitals, no spaces; what a bank statement shows as a reference. */
    public static function reference(string $raw): ?string
    {
        $clean = strtoupper((string) preg_replace('/\s+/u', '', $raw));

        return preg_match('/^[A-Z0-9.\/_-]{4,64}$/D', $clean) === 1 ? $clean : null;
    }

    public static function senderName(string $raw): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $raw));

        return mb_check_encoding($clean, 'UTF-8') && preg_match('/^[^\p{Cc}<>]{2,120}$/Du', $clean) === 1 ? $clean : null;
    }

    /** MC-4: a real date, not after today and at most 90 days ago, in Nigeria. */
    public static function receivedOn(string $raw, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $zone = new \DateTimeZone(self::BANK_TIME_ZONE);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $zone);
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            return null;
        }
        $today = \DateTimeImmutable::createFromFormat('!Y-m-d', $now->setTimezone($zone)->format('Y-m-d'), $zone);
        if ($today === false || $date > $today || $date < $today->modify('-' . self::MAX_AGE_DAYS . ' days')) {
            return null;
        }

        return $date;
    }

    /**
     * A decision's shape, without the code.
     *
     * @param array<array-key, mixed> $input
     * @param list<string> $fields
     * @return array{0: string, 1: string} the credit and the note
     */
    private function decision(string $staffId, ClientContext $client, array $input, array $fields): array
    {
        $keys = array_keys($input);
        sort($keys);
        $id = $input['id'] ?? null;
        $note = is_string($input['note'] ?? null) ? Refunds::note($input['note']) : null;
        if ($keys !== $fields || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1
            || !in_array($input['stage'] ?? null, [self::STAGE_CREDIT, self::STAGE_REVERSAL], true) || !is_string($note)) {
            throw $this->refused($staffId, $client, ManualCreditRefused::INVALID);
        }

        return [$id, $note];
    }

    private function prepare(string $staffId, ClientContext $client, Permission $permission): void
    {
        $this->authorizer->authorize($staffId, $permission, $client);
        $this->limit('staff:manual_credit:' . $staffId, self::WRITES_PER_HOUR, 3600);
    }

    /** The shape is checked first, so a malformed request never spends a recovery code. */
    private function code(string $staffId, ClientContext $client, mixed $code): void
    {
        $this->limit('staff:manual_credit_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, ManualCreditRefused::STEP_UP);
        }
    }

    private function switchedOn(string $staffId, ClientContext $client): void
    {
        if (!$this->switches->isOn(OperatingSwitch::ManualBankCredit)) {
            throw $this->refused($staffId, $client, ManualCreditRefused::OFF);
        }
    }

    /**
     * @param \Closure(): ManualCreditChange $step
     * @throws ManualCreditRefused
     */
    private function attempt(string $staffId, ClientContext $client, \Closure $step, ?string $accountId = null): ManualCreditChange
    {
        try {
            return $step();
        } catch (ManualCreditRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $e->reason === ManualCreditRefused::NOT_FOUND ? null : $accountId);
        }
    }

    private function limit(string $key, int $times, int $seconds): void
    {
        $retry = $this->limiter->hit($key, $times, $seconds);
        if ($retry > 0) {
            throw new ManualCreditRefused(ManualCreditRefused::THROTTLED, $retry);
        }
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $accountId = null): ManualCreditRefused
    {
        $this->audit->record(AuditEventType::PAYMENT_MANUAL_CREDIT_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: ['actor' => $staffId, 'reason' => $reason]);

        return new ManualCreditRefused($reason);
    }

    /**
     * MC-10, MC-11: audited, and Billing and the staff managers told. Never
     * the sender's name, the bank reference or a note.
     *
     * @param array<string, string> $extra
     */
    private function finish(string $type, string $event, string $staffId, ClientContext $client, ManualCreditChange $done, array $extra = []): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, accountId: $done->accountId, details: [
            'actor' => $staffId,
            'manual_credit' => $done->id,
            'number' => strtolower($done->number),
            'amount_minor' => $done->amount->minorUnits,
            'currency' => strtolower($done->amount->currency->value),
        ] + $extra);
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
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_MANUAL_CREDIT, [
                    'name' => $member['full_name'],
                    'event' => $event,
                    'number' => $done->number,
                    'account' => $done->accountId,
                    'amount_minor' => (string) $done->amount->minorUnits,
                    'currency' => $done->amount->currency->value,
                    'actor_name' => $actor,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('payments.manual_credit_notice_failed', ['manual_credit' => $done->id, 'error' => $e::class]);
        }
    }

    /** MC-10: the account owner's receipt, and word when it is taken back. */
    private function tellOwner(string $event, ManualCreditChange $done): void
    {
        try {
            $owner = $this->store->owner($done->accountId);
            if ($owner === null) {
                $this->logger->warning('payments.manual_credit_no_owner', ['manual_credit' => $done->id]);

                return;
            }
            $this->outbox->enqueue(new EmailAddress($owner['email']), EmailTemplates::MANUAL_CREDIT, [
                'name' => $owner['name'],
                'event' => $event,
                'number' => $done->number,
                'amount_minor' => (string) $done->amount->minorUnits,
                'currency' => $done->amount->currency->value,
                'received_on' => $done->receivedOn->format('Y-m-d'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('payments.manual_credit_notice_failed', ['manual_credit' => $done->id, 'error' => $e::class]);
        }
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
