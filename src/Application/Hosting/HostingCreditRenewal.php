<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingCreditRenewalStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * Turning "Renew from account credit" on or off for a hosting service
 * (THREAT-MODEL-HOSTING.md HO-46). Nothing here takes money: the run does
 * (HostingCreditRenewalRun).
 */
final readonly class HostingCreditRenewal
{
    private const int PER_HOUR = 20;

    public function __construct(
        private HostingCreditRenewalStore $store,
        private BillingStore $billing,
        private AccountCredit $credit,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private string $termsVersion,
    ) {
    }

    /** @return array{credit: array{amount: int, currency: string, on_hold: bool}|null, terms_version: string, services: list<array{service_id: string, enabled: bool, last_outcome: ?string}>} */
    public function view(string $accountId): array
    {
        $billing = $this->billing->find($accountId);
        $standing = $billing === null ? null : $this->credit->standing($accountId, $billing->currency);
        $services = [];
        foreach ($this->store->forAccount($accountId) as $id => $service) {
            $services[] = ['service_id' => $id, 'enabled' => $service['enabled'], 'last_outcome' => $service['last_outcome']];
        }

        return [
            'credit' => $billing === null || $standing === null ? null : ['amount' => $standing->balance, 'currency' => $billing->currency->value, 'on_hold' => $standing->onHold],
            'terms_version' => $this->termsVersion,
            'services' => $services,
        ];
    }

    /**
     * @param array<array-key, mixed> $input service_id, enabled, and accept_terms when turning it on
     * @return array{enabled: bool}
     * @throws PlanChangeRefused
     */
    public function change(string $identityId, string $accountId, ClientContext $client, array $input): array
    {
        $serviceId = $input['service_id'] ?? null;
        $enabled = $input['enabled'] ?? null;
        if (array_diff(array_keys($input), ['service_id', 'enabled', 'accept_terms']) !== [] || !is_string($serviceId) || preg_match('/^[a-f0-9]{32}$/D', $serviceId) !== 1 || !is_bool($enabled)) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        // It authorises future payments, so this is asked here as well as on the route.
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::PaymentsMake)) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_ALLOWED);
        }
        $service = $this->store->forAccount($accountId)[$serviceId] ?? throw new PlanChangeRefused(PlanChangeRefused::NOT_FOUND);
        if ($service['enabled'] === $enabled) {
            return ['enabled' => $enabled];
        }
        if ($enabled && ($input['accept_terms'] ?? null) !== true) {
            throw new PlanChangeRefused(PlanChangeRefused::TERMS_REQUIRED);
        }
        if ($enabled && !$service['renews']) {
            throw new PlanChangeRefused(PlanChangeRefused::RENEWAL_OFF);
        }
        $retry = $this->limiter->hit('hosting:credit-renewal:' . $accountId, self::PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PlanChangeRefused(PlanChangeRefused::TOO_MANY, $retry);
        }
        $this->store->record($serviceId, $accountId, $identityId, $enabled, $this->termsVersion, $this->clock->now());
        $this->audit->record(AuditEventType::HOSTING_CREDIT_RENEWAL_CHANGED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['service' => $serviceId, 'enabled' => $enabled]);

        return ['enabled' => $enabled];
    }
}
