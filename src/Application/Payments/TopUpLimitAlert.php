<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Tells Billing when an account reaches the hourly limit of top-ups
 * (THREAT-MODEL-PAYMENTS.md PT-92): many tries in a row is what testing
 * stolen cards looks like. At most one alert per account and day, and best
 * effort: the refusal stands and is in the audit log whatever happens here.
 */
final readonly class TopUpLimitAlert
{
    public function __construct(
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private RateLimiter $limiter,
        private Logger $logger,
    ) {
    }

    public function reached(string $accountId): void
    {
        try {
            if ($this->limiter->hit('payments:topup-alert:' . hash('sha256', $accountId), 1, 86_400) > 0) {
                return;
            }
            $members = $this->staff->activeHoldersOf([StaffRole::Billing]) ?: $this->staff->activeHoldersOf([StaffRole::SecurityAdmin]);
            foreach ($members as $member) {
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_TOP_UP_LIMIT, ['name' => $member['full_name'], 'account' => $accountId]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('payments.top_up_alert_failed', ['account' => $accountId, 'error' => $e::class]);
        }
    }
}
