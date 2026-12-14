<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff ask for a registered domain to be made private
 * (THREAT-MODEL-PROVISIONING.md PV-123): `provisioning.job.manage`, the PV-25
 * limits, a reason and the member's own fresh code. Staff can never make a
 * domain public: only the customer's consent does (PV-115). Every request and
 * refusal is audited; nothing here calls a registrar.
 */
final readonly class StaffDomainPrivacy
{
    /** PV-123: the PV-25 limits, shared with the other staff job actions. */
    public const int ACTIONS_PER_HOUR = 30;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    public const int REASON_MAX = 500;
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private DomainPrivacyStore $store,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input domain_id, reason, code
     * @throws DomainPrivacyRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function makePrivate(string $staffId, ClientContext $client, array $input): OwnedDomain
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        foreach ([['staff:job_action:', self::ACTIONS_PER_HOUR, 3600], ['staff:job_action_step_up:', self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW]] as [$key, $limit, $window]) {
            $retry = $this->limiter->hit($key . $staffId, $limit, $window);
            if ($retry > 0) {
                throw new DomainPrivacyRefused(DomainPrivacyRefused::THROTTLED, $retry);
            }
        }
        $keys = array_keys($input);
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $actor = ['actor' => $staffId, 'by' => NewPrivacyChange::STAFF];
        // PV-25: the shape first, so a malformed request never spends a recovery code.
        if ($keys !== ['code', 'domain_id', 'reason'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1
            || preg_match('/^[^\p{Cc}]{1,' . self::REASON_MAX . '}$/Du', $reason) !== 1) {
            throw $this->refused($client, null, $actor, DomainPrivacyRefused::INVALID);
        }
        $actor['domain'] = $domainId;
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($client, null, $actor, DomainPrivacyRefused::STEP_UP);
        }
        // The customer's 24-hour limit does not apply to staff (PV-123); the store ignores it for them.
        $result = $this->store->add(
            new NewPrivacyChange($domainId, null, WhoisPrivacy::Private, NewPrivacyChange::STAFF, $staffId, $reason, null, $this->clock->now()),
            DomainPrivacy::CUSTOMER_LIMIT,
            DomainPrivacy::WINDOW_SECONDS,
        );
        if ($result->result !== PrivacyRequestResult::ADDED || $result->changeId === null) {
            throw $this->refused($client, $result->accountId, $actor, $result->result);
        }
        $this->audit->record(AuditEventType::DOMAIN_PRIVACY_CHANGE_REQUESTED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $actor + [
            'change' => $result->changeId,
            'privacy' => WhoisPrivacy::Private->value,
        ]);

        return $this->store->find(null, $domainId) ?? throw new DomainPrivacyRefused(DomainPrivacyRefused::NOT_FOUND);
    }

    /** @param array<string, string> $actor */
    private function refused(ClientContext $client, ?string $accountId, array $actor, string $reason): DomainPrivacyRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_PRIVACY_CHANGE_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $actor + ['reason' => $reason]);

        return new DomainPrivacyRefused($reason);
    }
}
