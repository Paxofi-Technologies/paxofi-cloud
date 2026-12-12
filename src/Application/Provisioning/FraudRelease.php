<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Orders\FraudReleaseReason;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff release an order held for fraud review (THREAT-MODEL-PROVISIONING.md
 * §4.7, PV-60 to PV-64): `provisioning.job.manage`, limits, a fixed reason and
 * the member's own fresh code, then one transaction in the job store that
 * moves the order to 'fulfilling' with its jobs. Rejecting is a full refund
 * (PV-63), not an action here. Every release and refusal is audited; nothing
 * here calls a provider and the customer is not emailed.
 */
final readonly class FraudRelease
{
    public const int RELEASES_PER_HOUR = 20;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['code', 'order_id', 'reason'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private ProvisioningJobStore $jobs,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /** @return list<array{code: string, label: string}> */
    public static function reasons(): array
    {
        return array_map(static fn (FraudReleaseReason $r): array => ['code' => $r->value, 'label' => $r->label()], FraudReleaseReason::cases());
    }

    /**
     * @param array<array-key, mixed> $input order_id, reason, code
     * @return int the jobs created
     * @throws FraudReleaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function release(string $staffId, ClientContext $client, array $input): int
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $retry = $this->limiter->hit('staff:fraud_release:' . $staffId, self::RELEASES_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new FraudReleaseRefused(FraudReleaseRefused::THROTTLED, $retry);
        }
        $retry = $this->limiter->hit('staff:fraud_release_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new FraudReleaseRefused(FraudReleaseRefused::THROTTLED, $retry);
        }
        // PV-60: the shape first, so a malformed request never spends a recovery code.
        $keys = array_keys($input);
        sort($keys);
        $orderId = $input['order_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? FraudReleaseReason::tryFrom($input['reason']) : null;
        if ($keys !== self::FIELDS || !is_string($orderId) || preg_match('/^[a-f0-9]{32}$/D', $orderId) !== 1 || $reason === null) {
            throw $this->refused($staffId, $client, FraudReleaseRefused::INVALID, null, null);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, FraudReleaseRefused::STEP_UP, $orderId, null);
        }

        $result = $this->jobs->releaseFraudHold($orderId, $this->clock->now());
        if ($result->result !== FraudReleaseResult::RELEASED) {
            throw $this->refused($staffId, $client, $result->result, $orderId, $result->accountId);
        }
        $this->audit->record(AuditEventType::ORDER_FRAUD_RELEASED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: [
            'actor' => $staffId,
            'order' => $orderId,
            'reason' => $reason->value,
            'jobs' => $result->jobs,
        ]);

        return $result->jobs;
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $orderId, ?string $accountId): FraudReleaseRefused
    {
        $details = ['actor' => $staffId, 'reason' => $reason];
        if ($orderId !== null) {
            $details['order'] = $orderId;
        }
        $this->audit->record(AuditEventType::ORDER_FRAUD_RELEASE_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $details);

        return new FraudReleaseRefused($reason);
    }
}
