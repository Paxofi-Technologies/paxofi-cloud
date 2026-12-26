<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Contracts\HostingDomainStore;

/** Answers "Check now" for a domain proof (THREAT-MODEL-HOSTING.md HO-8), a few each time. */
final readonly class HostingDomainProofWorker
{
    private const int PER_RUN = 3;

    public function __construct(private HostingDomainStore $domains, private HostingDomainProofReader $reader, private Clock $clock)
    {
    }

    public function runOnce(): int
    {
        $due = $this->domains->dueProofs(self::PER_RUN);
        foreach ($due as $proof) {
            $code = match ($this->reader->shows(HostingDomainProof::recordName($proof->domain), HostingDomainProof::recordValue($proof->token))) {
                true => HostingDomainProof::VERIFIED,
                false => HostingDomainProof::MISSING,
                null => HostingDomainProof::NO_ANSWER,
            };
            $this->domains->recordCheck($proof->id, $code, $this->clock->now());
        }

        return count($due);
    }
}
