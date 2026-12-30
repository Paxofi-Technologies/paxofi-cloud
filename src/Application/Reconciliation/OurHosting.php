<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

/** Our hosting services on one server (THREAT-MODEL-RECONCILIATION.md RC-7). */
interface OurHosting
{
    /** @return array<string, array{domain: string, state: string, settled: bool}> by user name; state as in HostingService, or 'removed' once its account was deleted; settled: nothing about it is changing or changed since $quietSince */
    public function onServer(string $serverId, \DateTimeImmutable $quietSince): array;
}
