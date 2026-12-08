<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Registrar;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\ApiCheckStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Application\Contracts\ProviderSyncRequests;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The API check tab of Domain costs (GO-10). Staff with `catalogue.view` see
 * the newest check; staff with `catalogue.manage` may ask the provider worker
 * to run one, at most once per 10 minutes and only once the registrar's
 * connection exists. The web tier never calls the registrar.
 */
final readonly class RegistrarApiCheckAdmin
{
    public function __construct(
        private string $provider,
        private string $credentialId,
        private StaffAuthorizer $authorizer,
        private ApiCheckStore $store,
        private ProviderSyncRequests $requests,
        private ProviderCredentialStatus $credentials,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return array{
     *     connected: bool, can_run: bool, pending_since: ?string, next_request_at: ?string,
     *     latest: ?array{checked_at: string, trigger: string, outcome: string, reason: ?string,
     *         calls: list<array{operation: string, status: int, outcome: string, content: string, bytes: int, shape: ?string}>}
     * }
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $latest = $this->store->latest($this->provider);
        $next = $this->nextRequestAt();

        return [
            'connected' => $this->connected(),
            'can_run' => $principal->can(Permission::CatalogueManage),
            'pending_since' => $this->requests->pendingSince($this->queue())?->format(\DATE_ATOM),
            'next_request_at' => $next !== null && $next > $this->clock->now() ? $next->format(\DATE_ATOM) : null,
            'latest' => $latest === null ? null : [
                'checked_at' => $latest->checkedAt->format(\DATE_ATOM),
                'trigger' => $latest->trigger,
                'outcome' => $latest->failure === null ? 'done' : 'failed',
                'reason' => $latest->failure,
                'calls' => array_map(static fn (ApiProbeResult $i): array => [
                    'operation' => $i->operation,
                    'status' => $i->status,
                    'outcome' => $i->outcome,
                    'content' => $i->content,
                    'bytes' => $i->bytes,
                    'shape' => $i->shape,
                ], $latest->items),
            ],
        ];
    }

    /**
     * Queues a check for the provider worker.
     *
     * @throws SyncRequestRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function requestCheck(string $staffId, ClientContext $client): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $now = $this->clock->now();
        $next = $this->nextRequestAt();
        $refusal = match (true) {
            !$this->connected() => [SyncRequestRefused::NOT_CONNECTED, 0],
            $next !== null && $next > $now => [SyncRequestRefused::TOO_SOON, max(1, $next->getTimestamp() - $now->getTimestamp())],
            default => null,
        };
        if ($refusal !== null) {
            $this->audit->record(AuditEventType::PROVIDER_PRICES_SYNC_REQUEST_REFUSED, AuditEvent::FAILURE, $client, details: [
                'actor' => $staffId,
                'provider' => $this->provider,
                'kind' => 'api_check',
                'reason' => $refusal[0],
            ]);

            throw new SyncRequestRefused($refusal[0], $refusal[1]);
        }

        $this->requests->add($this->queue(), $staffId, $now);
        $this->audit->record(AuditEventType::PROVIDER_PRICES_SYNC_REQUESTED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'provider' => $this->provider,
            'kind' => 'api_check',
        ]);
    }

    private function queue(): string
    {
        return RegistrarApiCheck::queue($this->provider);
    }

    private function connected(): bool
    {
        return isset($this->credentials->configured()[$this->credentialId]);
    }

    private function nextRequestAt(): ?\DateTimeImmutable
    {
        return $this->requests->lastRequestedAt($this->queue())?->modify('+' . DomainCostAdmin::REQUEST_INTERVAL_SECONDS . ' seconds');
    }
}
