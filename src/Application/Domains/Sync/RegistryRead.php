<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/**
 * What we keep about one domain's reads (PV-304): fixed codes and dates
 * only, never registrar text or registrant data.
 */
final readonly class RegistryRead
{
    public function __construct(
        public string $domainId,
        public \DateTimeImmutable $readAt,
        /** found, not_at_registrar, or the unknown code. */
        public string $code,
        /** The registry expiry from the last read that found the domain (UTC date). */
        public ?\DateTimeImmutable $registryExpiry,
        /** PV-306: the first of the current run of "not at registrar" answers. */
        public ?\DateTimeImmutable $missingSince,
        /** PV-306: when the domain was marked gone at the registrar. */
        public ?\DateTimeImmutable $goneAt,
        /** PV-307: the registry expiry of the last read that differed from ours by more than 2 days. */
        public ?\DateTimeImmutable $differsExpiry,
        /** PV-307: the registry expiry staff were last told about. */
        public ?\DateTimeImmutable $differsToldExpiry,
        /** PV-308: the first of the current run of unknown answers. */
        public ?\DateTimeImmutable $unknownSince,
        /** PV-331: when the registrant's verification was last read, if ever. */
        public ?\DateTimeImmutable $verificationReadAt = null,
        /** PV-331: whether that read said the registrant confirmed their email. */
        public ?bool $verified = null,
        /** PV-331: when the registrar says they confirmed it. */
        public ?\DateTimeImmutable $verifiedAt = null,
    ) {
    }
}
