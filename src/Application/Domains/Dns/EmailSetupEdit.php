<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Domain\Dns\EmailSetup;
use PaxofiCloud\Domain\Dns\HostingRecords;

/** An email set-up, or pointing a domain to our hosting (THREAT-MODEL-HOSTING.md HO-38), as the customer confirmed it, for the store to apply under the domain's lock (PV-368, PV-372). */
final readonly class EmailSetupEdit
{
    /**
     * @param string $plan the fingerprint of the plan the customer saw
     * @param bool $replace whether the customer agreed to the removals (PV-369)
     */
    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $actorId,
        public EmailSetup|HostingRecords $setup,
        public string $plan,
        public bool $replace,
        public \DateTimeImmutable $now,
    ) {
    }

    /** @param list<ZoneRecord> $existing every record of the domain's zone */
    public function planFor(OwnedDomain $domain, array $existing, int $maxRecords): EmailSetupPlan
    {
        return $this->setup instanceof EmailSetup
            ? EmailSetupPlan::decide($domain, $existing, $this->setup, $maxRecords, $this->now)
            : EmailSetupPlan::forHosting($domain, $existing, $this->setup, $maxRecords, $this->now);
    }

    /** Why this plan, made again under the lock, is not applied; null when it is. */
    public function refusal(EmailSetupPlan $plan): ?string
    {
        return match (true) {
            $plan->refusal !== null => $plan->refusal,
            !hash_equals($plan->fingerprint(), $this->plan) => DnsEditResult::PLAN_CHANGED,
            $plan->upToDate() => DnsEditResult::UNCHANGED,
            $plan->removed !== [] && !$this->replace => DnsEditResult::CONFIRM_REMOVAL,
            default => null,
        };
    }
}
