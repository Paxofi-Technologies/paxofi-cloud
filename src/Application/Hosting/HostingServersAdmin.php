<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DuplicateHostingServer;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerHostName;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Hosting servers page (THREAT-MODEL-HOSTING.md HO-2 to HO-4).
 * Servers receive a WHM token, so the page needs the same permission as
 * provider credentials, and every change a fresh code. A server is never
 * deleted and its host name never changes: customers' accounts live on it.
 */
final readonly class HostingServersAdmin
{
    public const int MIN_DISK_GB = 10;
    public const int MAX_DISK_GB = 60000;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private HostingServerStore $servers,
        private HostingPlanStore $plans,
        private HostingStepUp $stepUp,
        private Clock $clock,
        private AuditTrail $audit,
        private string $hostSuffix,
        private bool $simulated,
        private ?ProviderCredentialStatus $credentials = null,
    ) {
    }

    /**
     * @return array{simulated: bool, host_suffix: string, servers: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::ProviderCredentialsManage, $client);
        $now = $this->clock->now();
        // Test sites have no tokens (HO-77); whether there is one, never anything about it (PC-2).
        $tokens = $this->simulated ? [] : ($this->credentials?->configured() ?? []);

        return [
            'simulated' => $this->simulated,
            'host_suffix' => $this->hostSuffix,
            'servers' => array_map(static fn (HostingServer $s): array => [
                'token_expires_on' => ($tokens[ProviderConnection::Whm->credentialId('prod', $s->id)]['review_due_on'] ?? null)?->format('Y-m-d'),
                'id' => $s->id,
                'name' => $s->name,
                'host_name' => $s->hostName,
                'state' => $s->state->value,
                'max_accounts' => $s->maxAccounts,
                'max_disk_percent' => $s->maxDiskPercent,
                'disk_gb' => $s->diskGb,
                'accounts' => $s->reading?->accounts,
                'disk_percent' => $s->reading?->diskPercent,
                'packages' => $s->reading === null ? [] : $s->reading->packages,
                'read_at' => $s->readAt?->format(\DATE_ATOM),
                'reading_fresh' => $s->hasFreshReading($now),
                'last_code' => $s->lastCode,
                'has_room' => $s->hasRoom($now),
            ], $this->servers->all()),
        ];
    }

    /**
     * Adds a server that takes no new accounts yet, or changes a server's name and limits.
     *
     * @param array<array-key, mixed> $input id (null for a new server), name, host_name (new servers only), max_accounts, max_disk_percent, disk_gb, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function save(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProviderCredentialsManage, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $id = $input['id'] ?? null;
        $name = $input['name'] ?? null;
        $maxAccounts = $input['max_accounts'] ?? null;
        $maxDisk = $input['max_disk_percent'] ?? null;
        // HO-3: the disk space set aside for customers' accounts, in GB; the reading measures their use against it.
        $diskGb = $input['disk_gb'] ?? null;
        $allowed = $id === null ? ['id', 'name', 'host_name', 'max_accounts', 'max_disk_percent', 'disk_gb', 'code'] : ['id', 'name', 'max_accounts', 'max_disk_percent', 'disk_gb', 'code'];
        if (array_diff(array_keys($input), $allowed) !== []
            || !is_string($name) || preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,39}$/uD', $name) !== 1
            || !is_int($maxAccounts) || $maxAccounts < 1 || $maxAccounts > 5000
            || !is_int($maxDisk) || $maxDisk < 10 || $maxDisk > 95
            || !is_int($diskGb) || $diskGb < self::MIN_DISK_GB || $diskGb > self::MAX_DISK_GB) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        $now = $this->clock->now();
        try {
            if ($id === null) {
                $host = $input['host_name'] ?? null;
                if (!is_string($host) || !ServerHostName::isOurs($host, $this->hostSuffix)) {
                    throw new HostingChangeRefused(HostingChangeRefused::HOST_NOT_ALLOWED);
                }
                $server = new HostingServer(bin2hex(random_bytes(16)), $name, $host, ServerState::Draining, $maxAccounts, $maxDisk, diskGb: $diskGb);
                $this->servers->add($server, $staffId, $now);
                $type = AuditEventType::HOSTING_SERVER_ADDED;
            } else {
                $server = $this->server($id);
                $this->servers->change($server->id, $name, $maxAccounts, $maxDisk, $diskGb, $staffId, $now);
                $type = AuditEventType::HOSTING_SERVER_CHANGED;
            }
        } catch (DuplicateHostingServer) {
            throw new HostingChangeRefused(HostingChangeRefused::TAKEN);
        }
        $this->audit->record($type, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'server' => $server->id, 'max_accounts' => $maxAccounts, 'max_disk_percent' => $maxDisk, 'disk_gb' => $diskGb]);
    }

    /**
     * @param array<array-key, mixed> $input id, state, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function move(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProviderCredentialsManage, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $to = is_string($input['state'] ?? null) ? ServerState::tryFrom($input['state']) : null;
        if ($to === null) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        $server = $this->server($input['id'] ?? null);
        if ($server->state === $to) {
            throw new HostingChangeRefused(HostingChangeRefused::MOVE_NOT_ALLOWED);
        }
        $now = $this->clock->now();
        if ($to === ServerState::Open) {
            $this->assertCanOpen($server, $now);
        }
        if (!$this->servers->move($server->id, $server->state, $to, $staffId, $now)) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        $this->audit->record(AuditEventType::HOSTING_SERVER_MOVED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'server' => $server->id, 'from' => $server->state->value, 'to' => $to->value]);
    }

    /** HO-1, HO-3: an open server has answered recently and offers the package of every active plan. */
    private function assertCanOpen(HostingServer $server, \DateTimeImmutable $now): void
    {
        if (!$server->hasFreshReading($now)) {
            throw new HostingChangeRefused(HostingChangeRefused::NO_FRESH_READING);
        }
        foreach ($this->plans->all() as $plan) {
            if ($plan->definition->state === PlanState::Active && !$server->offers($plan->package)) {
                throw new HostingChangeRefused(HostingPlan::PACKAGE_MISSING);
            }
        }
    }

    private function server(mixed $id): HostingServer
    {
        if (!is_string($id) || preg_match('/^[a-z0-9]{32}$/D', $id) !== 1) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }

        return $this->servers->find($id) ?? throw new HostingChangeRefused(HostingChangeRefused::NOT_FOUND);
    }
}
