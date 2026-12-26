<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * Turning auto-renew from account credit on or off for a domain, and what
 * My domains shows about it (THREAT-MODEL-PROVISIONING.md PV-235, PV-236,
 * PV-243). The caller has already checked the session. Nothing here takes
 * money: the run does that (DomainAutoRenewWorker).
 */
final readonly class DomainAutoRenew
{
    /** PV-236: changes per account an hour. */
    public const int PER_HOUR = 20;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private DomainPrivacyStore $domains,
        private DomainAutoRenewStore $store,
        private DomainRenewal $renewal,
        private BillingStore $billing,
        private AccountCredit $credit,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private string $termsVersion,
    ) {
    }

    /**
     * PV-236. Asking for the state the domain is already in writes nothing.
     *
     * @return array{domain_id: string, enabled: bool, changed: bool}
     * @throws DomainAutoRenewRefused
     */
    public function change(string $identityId, string $accountId, string $domainId, bool $enabled, bool $acceptTerms, ClientContext $client): array
    {
        if (preg_match(self::ID, $domainId) !== 1) {
            throw new DomainAutoRenewRefused(DomainAutoRenewRefused::MALFORMED);
        }
        // Turning it on authorises future payments, so payments.make, checked again here as well as on the route.
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::PaymentsMake)) {
            throw new DomainAutoRenewRefused(DomainAutoRenewRefused::NOT_ALLOWED);
        }
        // The account's own domain only; another account's is the same as an unknown id.
        $domain = $this->domains->find($accountId, $domainId) ?? throw new DomainAutoRenewRefused(DomainAutoRenewRefused::NOT_FOUND);
        if (($this->store->current($domain->id)->enabled ?? false) === $enabled) {
            return ['domain_id' => $domain->id, 'enabled' => $enabled, 'changed' => false];
        }
        if ($enabled) {
            if (!$acceptTerms) {
                throw new DomainAutoRenewRefused(DomainAutoRenewRefused::TERMS_REQUIRED);
            }
            if (!$this->renewal->autoRenewOffered($domain)) {
                throw new DomainAutoRenewRefused(DomainAutoRenewRefused::UNAVAILABLE);
            }
        }
        $retry = $this->limiter->hit('domain-auto-renew:' . hash('sha256', $accountId), self::PER_HOUR, 3600);
        if ($retry > 0) {
            throw new DomainAutoRenewRefused(DomainAutoRenewRefused::TOO_MANY, $retry);
        }
        $this->store->record(bin2hex(random_bytes(16)), $domain->id, $accountId, $identityId, $enabled, $this->termsVersion, $this->clock->now());
        // PV-244: ids and on/off only.
        $this->audit->record(AuditEventType::DOMAIN_AUTO_RENEW_CHANGED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
            'domain' => $domain->id,
            'enabled' => $enabled,
        ]);

        return ['domain_id' => $domain->id, 'enabled' => $enabled, 'changed' => true];
    }

    /**
     * PV-243: the account's available credit in its billing currency (null
     * before billing details exist) and, for each domain given, whether
     * auto-renew is on, whether it can be offered, and the last run's result
     * for the current term.
     *
     * @param list<OwnedDomain> $domains the account's own, as listed for it
     * @return array{credit: array{amount: int, currency: string, on_hold: bool}|null, terms_version: string, domains: list<array<string, mixed>>}
     */
    public function view(string $accountId, array $domains): array
    {
        $billing = $this->billing->find($accountId);
        $standing = $billing === null ? null : $this->credit->standing($accountId, $billing->currency);
        $credit = $billing === null || $standing === null ? null : [
            'amount' => $standing->balance,
            'currency' => $billing->currency->value,
            'on_hold' => $standing->onHold,
        ];
        $own = array_values(array_filter($domains, static fn (OwnedDomain $d): bool => $d->accountId === $accountId));
        $statuses = $own === [] ? [] : $this->store->statuses($accountId, array_map(static fn (OwnedDomain $d): string => $d->id, $own));
        $rows = [];
        foreach ($own as $domain) {
            $status = $statuses[$domain->id] ?? null;
            $rows[] = [
                'domain_id' => $domain->id,
                'enabled' => $status->enabled ?? false,
                'offered' => $this->renewal->autoRenewOffered($domain),
                'last_outcome' => $status?->lastOutcome,
                'last_order_number' => $status?->lastOrderNumber,
                'last_run_at' => $status?->lastRunAt?->format(\DATE_ATOM),
            ];
        }

        return ['credit' => $credit, 'terms_version' => $this->termsVersion, 'domains' => $rows];
    }
}
