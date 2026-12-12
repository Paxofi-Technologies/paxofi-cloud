<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Monitoring\ReachResult;

/**
 * Check now (THREAT-MODEL-SERVICE-STATUS.md SS-7): can this worker reach a
 * fixed service host? DNS to public addresses only, then a verified TLS
 * handshake on port 443. No HTTP request and no credential is sent.
 */
interface ServiceReachability
{
    public function reach(string $host): ReachResult;
}
