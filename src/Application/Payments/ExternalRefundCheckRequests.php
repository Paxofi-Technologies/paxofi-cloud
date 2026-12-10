<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ExternalRefundStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * "Check the gateway for refunds" on the order detail (THREAT-MODEL-PAYMENTS.md
 * §13.3, ER-7, PT-70, PT-71). The web tier holds no gateway key: a request
 * only makes the payment's outside-refund check due now, and the payments
 * worker does the lookup on its next run.
 */
final readonly class ExternalRefundCheckRequests
{
    public const int REQUESTS_PER_HOUR = 20;
    private const string REFERENCE = '/^PXC-[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

    public function __construct(
        private ExternalRefundStore $store,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @return 'queued'|'not_found'|'not_eligible'
     * @throws StaffPermissionDenied
     * @throws ExternalRefundCheckThrottled
     */
    public function request(string $staffId, string $reference, ClientContext $client): string
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $wait = $this->limiter->hit('refunds:external_check:' . $staffId, self::REQUESTS_PER_HOUR, 3600);
        if ($wait > 0) {
            throw new ExternalRefundCheckThrottled($wait);
        }
        if (preg_match(self::REFERENCE, $reference) !== 1) {
            return 'not_found';
        }
        $result = $this->store->requestCheck($reference, $this->clock->now());
        if ($result['outcome'] === 'queued') {
            $this->audit->record(AuditEventType::REFUND_EXTERNAL_CHECK_REQUESTED, AuditEvent::SUCCESS, $client, accountId: $result['account_id'], details: [
                'actor' => $staffId,
                'payment' => $result['attempt_id'] ?? '',
            ]);
        }

        return $result['outcome'];
    }
}
