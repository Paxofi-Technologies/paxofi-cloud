<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Existing domains page (THREAT-MODEL-EXISTING-DOMAINS.md ED-17 to
 * ED-19). It never calls a registrar: "Sync now" leaves a request for the
 * provider worker. Everyone who may see customers sees the list; syncing and
 * hiding need `provisioning.job.manage`.
 */
final readonly class ExistingDomainsAdmin
{
    /** Registrar => whether its list is built (ED-6). */
    public const array REGISTRARS = [
        ProviderConnection::DomainNameApi->value => true,
        ProviderConnection::Namecheap->value => true,
        ProviderConnection::Dynadot->value => false,
        ProviderConnection::Spaceship->value => false,
        ProviderConnection::Go54->value => false,
    ];
    public const int SYNC_EVERY_SECONDS = 600;
    public const int LIMIT = 200;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private ExistingDomainStore $store,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private bool $simulated,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query state, registrar, search
     * @return array<string, mixed>
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client, array $query): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $state = in_array($query['state'] ?? null, ['hidden', 'gone'], true) ? $query['state'] : 'waiting';
        $registrar = is_string($query['registrar'] ?? null) && isset(self::REGISTRARS[$query['registrar']]) ? $query['registrar'] : null;
        $search = is_string($query['search'] ?? null) ? substr((string) preg_replace('/[^a-z0-9.-]/', '', strtolower($query['search'])), 0, 253) : '';
        $registrars = [];
        foreach (self::REGISTRARS as $name => $supported) {
            $sync = $this->store->sync($name);
            $registrars[] = [
                'registrar' => $name,
                'supported' => $supported,
                'waiting' => $sync->requestedAt !== null,
                'tried_at' => $sync->triedAt?->format(\DATE_ATOM),
                'completed_at' => $sync->completedAt?->format(\DATE_ATOM),
                'last_code' => $sync->lastCode,
                'found' => $sync->found,
                'unreadable' => $sync->unreadable,
            ];
        }

        return [
            'simulated' => $this->simulated,
            'can_manage' => $principal->can(Permission::ProvisioningJobManage),
            'registrars' => $registrars,
            'counts' => $this->store->counts(),
            'domains' => array_map(
                static fn (array $d): array => ['expires_at' => $d['expires_at']?->format(\DATE_ATOM)] + $d,
                $this->store->search($state, $registrar, $search, self::LIMIT),
            ),
            'limit' => self::LIMIT,
        ];
    }

    /**
     * @param array<array-key, mixed> $input registrar: one of them, or null for all
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function sync(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $supported = array_keys(array_filter(self::REGISTRARS));
        $asked = $input['registrar'] ?? null;
        if (array_keys($input) !== ['registrar'] || ($asked !== null && !in_array($asked, $supported, true))) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $wait = 0;
        $requested = 0;
        foreach ($asked === null ? $supported : [$asked] as $registrar) {
            // ED-18: one request for each registrar every 10 minutes, whoever asks.
            $retry = $this->limiter->hit('existing-domains:sync:' . $registrar, 1, self::SYNC_EVERY_SECONDS);
            if ($retry > 0) {
                $wait = $wait === 0 ? $retry : min($wait, $retry);
                continue;
            }
            $this->store->request($registrar, $this->clock->now());
            $requested++;
            $this->audit->record(AuditEventType::EXISTING_DOMAINS_SYNC_REQUESTED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'registrar' => $registrar]);
        }
        if ($requested === 0) {
            throw new ExistingDomainRefused(ExistingDomainRefused::THROTTLED, $wait);
        }
    }

    /**
     * @param array<array-key, mixed> $input id, hidden
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function hide(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $id = $input['id'] ?? null;
        $hidden = $input['hidden'] ?? null;
        if (count($input) !== 2 || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !is_bool($hidden)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        if (!$this->store->hide($id, $hidden, $staffId, $this->clock->now())) {
            throw new ExistingDomainRefused(ExistingDomainRefused::NOT_FOUND);
        }
        $this->audit->record($hidden ? AuditEventType::EXISTING_DOMAIN_HIDDEN : AuditEventType::EXISTING_DOMAIN_SHOWN, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'domain' => $id]);
    }
}
