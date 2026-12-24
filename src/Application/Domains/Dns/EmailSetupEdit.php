<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\EmailSetup;

/** An email set-up as the customer confirmed it, for the store to apply under the domain's lock (PV-368, PV-372). */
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
        public EmailSetup $setup,
        public string $plan,
        public bool $replace,
        public \DateTimeImmutable $now,
    ) {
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
