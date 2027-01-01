<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Tells Billing about a transfer that needs a person (THREAT-MODEL-PAYMENTS.md
 * BT-7, BT-9, BT-10): one we could not place, one Paystack never confirmed,
 * and one that took an account past the top-up limits. Billing, or the
 * security admins when nobody holds Billing, as for PT-92. Best effort: the
 * transfer's state and the audit log stand whatever happens here.
 */
final readonly class TransferAlerts
{
    public const string UNPLACED = 'unplaced';
    public const string UNRESOLVED = 'unresolved';
    public const string OVER_LIMIT = 'over_limit';

    public function __construct(
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private RateLimiter $limiter,
        private Logger $logger,
    ) {
    }

    public function unplaced(string $transferId, string $reference, string $reason): void
    {
        $this->send(self::UNPLACED, ['transfer' => $transferId, 'reference' => $reference, 'reason' => $reason]);
    }

    public function unresolved(string $transferId, string $reference, string $reason): void
    {
        $this->send(self::UNRESOLVED, ['transfer' => $transferId, 'reference' => $reference, 'reason' => $reason]);
    }

    /** At most once a day for an account. */
    public function overLimit(string $accountId): void
    {
        try {
            if ($this->limiter->hit('payments:transfer-limit-alert:' . hash('sha256', $accountId), 1, 86_400) > 0) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->error('payments.transfer_alert_failed', ['kind' => self::OVER_LIMIT, 'error' => $e::class]);

            return;
        }
        $this->send(self::OVER_LIMIT, ['account' => $accountId]);
    }

    /** @param array<string, string> $parameters */
    private function send(string $kind, array $parameters): void
    {
        try {
            $members = $this->staff->activeHoldersOf([StaffRole::Billing]) ?: $this->staff->activeHoldersOf([StaffRole::SecurityAdmin]);
            foreach ($members as $member) {
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_TRANSFER_REVIEW, ['name' => $member['full_name'], 'kind' => $kind] + $parameters);
            }
        } catch (\Throwable $e) {
            $this->logger->error('payments.transfer_alert_failed', ['kind' => $kind, 'error' => $e::class]);
        }
    }
}
