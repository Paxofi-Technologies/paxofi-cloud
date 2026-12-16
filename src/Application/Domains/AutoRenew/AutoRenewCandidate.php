<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/**
 * A domain with auto-renew on whose current term ends within the run window
 * (PV-237), with the identity that turned it on (PV-238) and the account
 * owner to email, if one is active.
 */
final readonly class AutoRenewCandidate
{
    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $name,
        public \DateTimeImmutable $expiresAt,
        public string $actorId,
        public bool $actorActive,
        public string $termsVersion,
        public ?string $ownerEmail,
        public string $ownerName,
    ) {
    }
}
