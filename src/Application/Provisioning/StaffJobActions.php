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
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff actions on provisioning jobs that need staff
 * (THREAT-MODEL-PROVISIONING.md §4.2, PV-25 to PV-31): retry, approve the
 * price, register again, give up; and switch the job's line to WHOIS
 * privacy (§4.14, PV-108 (2)). `provisioning.job.manage`, limits, the
 * member's own fresh code, then one transaction in the job store. Every
 * action and every refusal is audited; nothing here calls a provider.
 */
final readonly class StaffJobActions
{
    public const int ACTIONS_PER_HOUR = 30;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['action', 'code', 'confirm_not_registered', 'job_id'];
    private const array PRIVATE_FIELDS = ['code', 'job_id', 'reason'];
    public const int REASON_MAX = 500;
    private const string MAKE_PRIVATE = 'make_private';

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

    /**
     * @param array<array-key, mixed> $input job_id, action, confirm_not_registered, code
     * @throws StaffJobActionRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function act(string $staffId, ClientContext $client, array $input): StaffJobAction
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $retry = $this->limiter->hit('staff:job_action:' . $staffId, self::ACTIONS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new StaffJobActionRefused(StaffJobActionRefused::THROTTLED, $retry);
        }
        $retry = $this->limiter->hit('staff:job_action_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new StaffJobActionRefused(StaffJobActionRefused::THROTTLED, $retry);
        }
        // PV-25: the shape first, so a malformed request never spends a recovery code.
        $keys = array_keys($input);
        sort($keys);
        $jobId = $input['job_id'] ?? null;
        $action = is_string($input['action'] ?? null) ? StaffJobAction::tryFrom($input['action']) : null;
        $confirmed = $input['confirm_not_registered'] ?? null;
        if ($keys !== self::FIELDS || !is_string($jobId) || preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1 || $action === null || !is_bool($confirmed)) {
            throw $this->refused($staffId, $client, StaffJobActionRefused::INVALID, null, null);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, StaffJobActionRefused::STEP_UP, $jobId, $action);
        }

        $result = $this->jobs->staffAction($jobId, $action, $confirmed, $this->clock->now());
        if ($result->result !== StaffActionResult::ACTED) {
            throw $this->refused($staffId, $client, $result->result, $jobId, $action, $result);
        }
        $this->audit->record(AuditEventType::PROVISIONING_JOB_ACTION, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: [
            'actor' => $staffId,
            'order' => $result->orderId ?? 'unknown',
            'job' => $jobId,
            'action' => $action->value,
            'was_code' => $result->lastCode ?? 'none',
            'uncertain' => $result->uncertain,
        ]);

        return $action;
    }

    /**
     * PV-108 (2): switch the line of a job that waits for staff to private,
     * with a reason. Staff can never switch a line to public (PV-T71). The
     * reason is kept with the change; the audit event names the job.
     *
     * @param array<array-key, mixed> $input job_id, reason, code
     * @throws StaffJobActionRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function makePrivate(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $retry = $this->limiter->hit('staff:job_action:' . $staffId, self::ACTIONS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new StaffJobActionRefused(StaffJobActionRefused::THROTTLED, $retry);
        }
        $retry = $this->limiter->hit('staff:job_action_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new StaffJobActionRefused(StaffJobActionRefused::THROTTLED, $retry);
        }
        $keys = array_keys($input);
        sort($keys);
        $jobId = $input['job_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($keys !== self::PRIVATE_FIELDS || !is_string($jobId) || preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1
            || preg_match('/^[^\p{Cc}]{1,' . self::REASON_MAX . '}$/Du', $reason) !== 1) {
            throw $this->refused($staffId, $client, StaffJobActionRefused::INVALID, null, null, actionName: self::MAKE_PRIVATE);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, StaffJobActionRefused::STEP_UP, $jobId, null, actionName: self::MAKE_PRIVATE);
        }

        $result = $this->jobs->makeLinePrivate($jobId, $staffId, $reason, $this->clock->now());
        if ($result->result !== StaffActionResult::ACTED) {
            throw $this->refused($staffId, $client, $result->result, $jobId, null, $result, self::MAKE_PRIVATE);
        }
        $this->audit->record(AuditEventType::PROVISIONING_LINE_MADE_PRIVATE, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: [
            'actor' => $staffId,
            'order' => $result->orderId ?? 'unknown',
            'job' => $jobId,
            'privacy' => 'private',
        ]);
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $jobId, ?StaffJobAction $action, ?StaffActionResult $result = null, ?string $actionName = null): StaffJobActionRefused
    {
        $details = ['actor' => $staffId, 'reason' => $reason];
        if ($jobId !== null) {
            $details['job'] = $jobId;
        }
        $name = $action !== null ? $action->value : $actionName;
        if ($name !== null) {
            $details['action'] = $name;
        }
        if ($result?->orderId !== null) {
            $details['order'] = $result->orderId;
        }
        $this->audit->record(AuditEventType::PROVISIONING_JOB_ACTION_REFUSED, AuditEvent::FAILURE, $client, accountId: $result?->accountId, details: $details);

        return new StaffJobActionRefused($reason);
    }
}
