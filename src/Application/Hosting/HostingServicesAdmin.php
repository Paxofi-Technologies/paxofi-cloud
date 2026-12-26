<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/** The admin Hosting accounts page (THREAT-MODEL-HOSTING.md HO-34): read only, and staff cannot open a customer's cPanel. */
final readonly class HostingServicesAdmin
{
    public const int LIMIT = 100;

    public function __construct(private StaffAuthorizer $authorizer, private HostingServiceStore $services)
    {
    }

    /**
     * @return array{services: list<array<string, mixed>>, limit: int}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client, string $domain): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $prefix = substr((string) preg_replace('/[^a-z0-9.-]/', '', strtolower($domain)), 0, 253);

        return [
            'services' => array_map(static fn (array $s): array => [
                'created_at' => $s['created_at']->format(\DATE_ATOM),
                'paid_until' => $s['paid_until']?->format(\DATE_ATOM),
            ] + $s, $this->services->search($prefix, self::LIMIT)),
            'limit' => self::LIMIT,
        ];
    }
}
