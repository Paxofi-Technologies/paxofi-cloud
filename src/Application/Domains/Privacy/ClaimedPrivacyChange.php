<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** A change the worker holds under a lease (PV-118). */
final readonly class ClaimedPrivacyChange
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        public string $orderId,
        public string $domain,
        public string $registrar,
        public bool $simulated,
        public WhoisPrivacy $privacy,
        public int $attempt,
        public string $leaseToken,
        /** PV-134: the account owner's email now, for Namecheap's forwarding address. */
        public ?string $ownerEmail = null,
    ) {
    }
}
