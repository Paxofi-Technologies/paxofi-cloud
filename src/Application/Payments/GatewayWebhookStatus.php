<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\WebhookStatusStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * "Webhooks received" on the Payment gateways page (THREAT-MODEL-PAYMENTS.md
 * §13.3, ER-9): per gateway, the URL to enter in its dashboard and the last
 * genuine and rejected webhook.
 */
final readonly class GatewayWebhookStatus
{
    public function __construct(private WebhookStatusStore $store, private StaffAuthorizer $authorizer, private string $appUrl)
    {
    }

    /**
     * @return list<array{gateway: string, webhook_url: string, last_genuine_at: ?string, last_genuine_event: ?string, last_rejected_at: ?string, last_rejected_reason: ?string}>
     * @throws StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::ProviderCredentialsManage, $client);
        $base = rtrim($this->appUrl, '/');

        return array_map(static fn (array $row): array => [
            'gateway' => $row['gateway'],
            'webhook_url' => $base . '/webhooks/' . $row['gateway'],
            'last_genuine_at' => $row['last_genuine_at']?->format(\DATE_ATOM),
            'last_genuine_event' => $row['last_genuine_event'],
            'last_rejected_at' => $row['last_rejected_at']?->format(\DATE_ATOM),
            'last_rejected_reason' => $row['last_rejected_reason'],
        ], $this->store->all());
    }
}
