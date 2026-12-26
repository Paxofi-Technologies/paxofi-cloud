<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Restore;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Domains\RestoreOffer;

/**
 * A customer asks staff to restore an expired domain
 * (THREAT-MODEL-PROVISIONING.md §4.28, PV-228 to PV-234). The caller has
 * already checked the session and the `domains.manage` permission. Nothing
 * here takes money or calls a registrar: the row and the staff alert are all.
 */
final readonly class DomainRestoreRequests
{
    /** PV-230: requests per account an hour. */
    public const int PER_HOUR = 10;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private DomainPrivacyStore $domains,
        private DomainRestoreRequestStore $store,
        private RateLimiter $limiter,
        private ProvisioningStaffAlerts $alerts,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{domain: OwnedDomain, replayed: bool}
     * @throws DomainRestoreRefused
     */
    public function request(string $identityId, string $accountId, string $domainId, ClientContext $client): array
    {
        if (preg_match(self::ID, $domainId) !== 1) {
            throw new DomainRestoreRefused(DomainRestoreRefused::MALFORMED);
        }
        // PV-229: the account's own domain only; another account's is the same as an unknown id.
        $domain = $this->domains->find($accountId, $domainId) ?? throw new DomainRestoreRefused(DomainRestoreRefused::NOT_FOUND);
        // PV-230: a second request for the same term returns the first, before any limit.
        if ($domain->restoreRequestedAt !== null) {
            return ['domain' => $domain, 'replayed' => true];
        }
        $now = $this->clock->now();
        $state = RenewalWindow::state($domain->expiresAt, $domain->graceDays, $now, $domain->redemptionDays);
        if (!RestoreOffer::offered($domain->registrar, $state)) {
            throw new DomainRestoreRefused(DomainRestoreRefused::NOT_OFFERED);
        }
        $retry = $this->limiter->hit('domain-restore:' . hash('sha256', $accountId), self::PER_HOUR, 3600);
        if ($retry > 0) {
            throw new DomainRestoreRefused(DomainRestoreRefused::TOO_MANY, $retry);
        }
        $added = $this->store->add(bin2hex(random_bytes(16)), $domain->id, $accountId, $identityId, $domain->expiresAt, $now);
        if ($added) {
            // PV-233: the domain id only.
            $this->audit->record(AuditEventType::DOMAIN_RESTORE_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['domain' => $domain->id]);
            // PV-231: best effort; the row stays even if the alert is lost.
            $this->alerts->restoreRequested($domain->alertSubject());
        }
        $fresh = $this->domains->find($accountId, $domainId) ?? throw new DomainRestoreRefused(DomainRestoreRefused::NOT_FOUND);

        return ['domain' => $fresh, 'replayed' => !$added];
    }
}
