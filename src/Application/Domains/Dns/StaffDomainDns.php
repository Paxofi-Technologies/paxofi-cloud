<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Customer DNS page (THREAT-MODEL-PROVISIONING.md §4.43, PV-359 to
 * PV-365). Staff with `customer.view` read one domain's records and changes
 * by its exact name. Staff with `provisioning.job.manage` and a fresh code
 * may send a stuck change again; the worker then sends the customer's own
 * records as they stand. Nothing here adds, changes or deletes a record, and
 * nothing here calls the DNS servers.
 */
final readonly class StaffDomainDns
{
    public const int SEARCHES_PER_MINUTE = 60;
    public const int VIEW_RECORD_WINDOW_SECONDS = 300;
    public const int RESENDS_PER_HOUR = 20;
    public const int CHANGES_SHOWN = 20;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const string ID = '/^[a-f0-9]{32}$/D';
    private const string NAME = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])$/D';

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private StaffDnsStore $store,
        private DnsZoneStore $zones,
        private DomainPrivacyStore $domains,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        /** PV-411: domains registered elsewhere whose DNS is kept with us. */
        private ?OutsideDomainStore $outside = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws StaffDnsRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function view(string $staffId, mixed $name, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $wait = $this->limiter->hit('staff:customer_dns:' . $staffId, self::SEARCHES_PER_MINUTE, 60);
        if ($wait > 0) {
            throw new StaffDnsRefused(StaffDnsRefused::THROTTLED, $wait);
        }
        $name = is_string($name) ? strtolower(trim($name)) : '';
        $name = str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
        if (preg_match(self::NAME, $name) !== 1) {
            throw new StaffDnsRefused(StaffDnsRefused::INVALID);
        }
        $now = $this->clock->now();
        $id = $this->store->domainNamed($name);
        $domain = $id === null ? null : $this->domains->find(null, $id);
        // PV-360: past its redemption period a domain has left us, as after a transfer out (PV-348).
        if ($domain !== null && $now >= RenewalWindow::redemptionEnds($domain->expiresAt, $domain->graceDays, $domain->redemptionDays)) {
            $domain = null;
        }
        $domain ??= $this->outside?->named($name);
        if ($domain === null) {
            $this->audit->record(AuditEventType::CUSTOMER_DNS_SEARCHED, AuditEvent::SUCCESS, $client, details: ['subject' => $staffId, 'result' => 'not_held']);

            throw new StaffDnsRefused(StaffDnsRefused::NOT_HELD);
        }
        if ($this->limiter->hit('customer-dns-viewed:' . $staffId . ':' . $domain->id, 1, self::VIEW_RECORD_WINDOW_SECONDS) === 0) {
            $this->audit->record(AuditEventType::CUSTOMER_DNS_VIEWED, AuditEvent::SUCCESS, $client, accountId: $domain->accountId, details: ['subject' => $staffId, 'domain' => $domain->id]);
        }

        return $domain instanceof OutsideDomain ? $this->outsidePage($domain, $now) : $this->page($domain, $now);
    }

    /**
     * PV-363: sends one stuck change again.
     *
     * @param array<array-key, mixed> $input change_id, code
     * @throws StaffDnsRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function resend(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        foreach ([['staff:dns_resend:', self::RESENDS_PER_HOUR, 3600], ['staff:dns_resend_step_up:', self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW]] as [$key, $limit, $window]) {
            $wait = $this->limiter->hit($key . $staffId, $limit, $window);
            if ($wait > 0) {
                throw new StaffDnsRefused(StaffDnsRefused::THROTTLED, $wait);
            }
        }
        $keys = array_keys($input);
        sort($keys);
        $changeId = $input['change_id'] ?? null;
        $details = ['actor' => $staffId];
        // The shape first, so a malformed request never spends a recovery code (PV-25).
        if ($keys !== ['change_id', 'code'] || !is_string($changeId) || preg_match(self::ID, $changeId) !== 1) {
            throw $this->refused($client, null, $details, StaffDnsRefused::INVALID);
        }
        $details['change'] = $changeId;
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($client, null, $details, StaffDnsRefused::STEP_UP);
        }
        $result = $this->store->resend($changeId, $this->clock->now());
        if ($result->domainId !== null) {
            $details['domain'] = $result->domainId;
        }
        if ($result->result !== DnsResendResult::QUEUED) {
            throw $this->refused($client, $result->accountId, $details, $result->result);
        }
        $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_RESENT, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $details);
    }

    /** @return array<string, mixed> */
    private function page(OwnedDomain $domain, \DateTimeImmutable $now): array
    {
        $holder = $this->store->holder($domain->id);
        $unavailable = DnsEditPlan::unavailable($domain, $now);
        $open = $unavailable === null && $domain->abuseHold === null;

        return [
            'domain' => [
                'id' => $domain->id,
                'name' => $domain->name,
                'simulated' => $domain->simulated,
                'expires_at' => $domain->expiresAt->format(\DATE_ATOM),
                'order_id' => $domain->orderId,
                'order_number' => $holder['order_number'],
                'owner_name' => $holder['owner_name'],
                'owner_email' => $holder['owner_email'],
                'nameservers' => $domain->nameServers,
                'uses_our_nameservers' => self::usesOurs($domain->nameServers),
                'abuse_hold' => $domain->abuseHold !== null,
                'unavailable_reason' => $unavailable,
            ],
        ] + $this->contents($domain->id, $open);
    }

    /** @return array<string, mixed> */
    private function outsidePage(OutsideDomain $domain, \DateTimeImmutable $now): array
    {
        $holder = $this->store->holder($domain->id);
        $unavailable = DnsEditPlan::unavailable($domain, $now);

        return [
            'domain' => [
                'id' => $domain->id,
                'name' => $domain->name,
                'simulated' => $domain->simulated,
                // Registered with another company: there is no order and we do not know its expiry.
                'outside' => true,
                'added_at' => $domain->addedAt->format(\DATE_ATOM),
                'expires_at' => null,
                'order_id' => null,
                'order_number' => null,
                'owner_name' => $holder['owner_name'],
                'owner_email' => $holder['owner_email'],
                'nameservers' => null,
                'uses_our_nameservers' => match ($domain->usesOurs) {
                    true => 'all',
                    false => 'none',
                    null => null,
                },
                'abuse_hold' => $domain->suspendedAt !== null,
                'unavailable_reason' => $unavailable,
            ],
        ] + $this->contents($domain->id, $unavailable === null);
    }

    /** @return array{records: list<array<string, mixed>>, changes: list<array<string, mixed>>} */
    private function contents(string $domainId, bool $open): array
    {
        return [
            'records' => array_map(
                static fn (ZoneRecord $r): array => $r->toArray() + ['updated_at' => $r->updatedAt?->format(\DATE_ATOM)],
                $this->zones->records($domainId),
            ),
            'changes' => array_map(static fn (StaffDnsChange $c): array => $c->toArray($open), $this->store->changes($domainId, self::CHANGES_SHOWN)),
        ];
    }

    /**
     * @param list<string>|null $hosts null when they were set at registration and never changed here
     * @return 'all'|'some'|'none'|null
     */
    private static function usesOurs(?array $hosts): ?string
    {
        if ($hosts === null) {
            return null;
        }
        if (!OurNameServers::anyIn($hosts)) {
            return 'none';
        }

        return array_diff($hosts, OurNameServers::HOSTS) === [] ? 'all' : 'some';
    }

    /** @param array<string, string> $details */
    private function refused(ClientContext $client, ?string $accountId, array $details, string $reason): StaffDnsRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_RESENT, AuditEvent::FAILURE, $client, accountId: $accountId, details: $details + ['reason' => $reason]);

        return new StaffDnsRefused($reason);
    }
}
