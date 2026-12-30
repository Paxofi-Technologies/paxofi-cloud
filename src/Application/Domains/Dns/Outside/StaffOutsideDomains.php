<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff stop the DNS of a domain registered elsewhere that is used for abuse,
 * and start it again (THREAT-MODEL-PROVISIONING.md PV-411). Like an abuse hold
 * on a registered domain (PV-336 to PV-338): `service.suspend.abuse`, a reason
 * and a fresh code each time, and a second person to start it again.
 */
final readonly class StaffOutsideDomains
{
    public const int ACTIONS_PER_HOUR = 30;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const int REASON_MAX = 500;

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private OutsideDomainStore $store,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input domain_id, suspend, reason, code
     * @throws OutsideDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function change(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendAbuse, $client);
        foreach ([['staff:outside_dns:', self::ACTIONS_PER_HOUR, 3600], ['staff:outside_dns_step_up:', self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW]] as [$key, $limit, $window]) {
            $retry = $this->limiter->hit($key . $staffId, $limit, $window);
            if ($retry > 0) {
                throw new OutsideDomainRefused(OutsideDomainRefused::TOO_MANY, $retry);
            }
        }
        $keys = array_keys($input);
        sort($keys);
        $id = $input['domain_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $suspend = $input['suspend'] ?? null;
        $details = ['actor' => $staffId];
        // The shape first, so a malformed request never spends a recovery code (PV-25).
        if ($keys !== ['code', 'domain_id', 'reason', 'suspend'] || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !is_bool($suspend)
            || preg_match('/^[^\p{Cc}]{1,' . self::REASON_MAX . '}$/Du', $reason) !== 1) {
            throw $this->refused($client, null, $details, OutsideDomainRefused::MALFORMED);
        }
        $details['domain'] = $id;
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($client, null, $details, OutsideDomainRefused::STEP_UP);
        }
        $domain = $this->store->find(null, $id) ?? throw $this->refused($client, null, $details, OutsideDomainRefused::NOT_FOUND);
        $now = $this->clock->now();
        if (!($suspend ? $this->store->suspend($id, $staffId, $reason, $now) : $this->store->restore($id, $staffId, $now))) {
            throw $this->refused($client, $domain->accountId, $details, OutsideDomainRefused::NOT_CHANGED);
        }
        // The written reason stays on the row, never in the audit log.
        $this->audit->record($suspend ? AuditEventType::OUTSIDE_DOMAIN_SUSPENDED : AuditEventType::OUTSIDE_DOMAIN_RESTORED, AuditEvent::SUCCESS, $client, accountId: $domain->accountId, details: $details);
    }

    /** @param array<string, string> $details */
    private function refused(ClientContext $client, ?string $accountId, array $details, string $reason): OutsideDomainRefused
    {
        $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $details + ['reason' => $reason]);

        return new OutsideDomainRefused($reason);
    }
}
