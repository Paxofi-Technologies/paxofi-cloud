<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;

/** One renewal of a hosting service (THREAT-MODEL-HOSTING.md HO-44, HO-47). */
final readonly class HostingRenewal
{
    public const string MAKING = 'making';
    public const string INVOICED = 'invoiced';
    public const string PAID = 'paid';
    public const string TAKEN_BACK = 'taken_back';
    public const string CANCELLED = 'cancelled';

    public function __construct(
        public string $id,
        public string $serviceId,
        public string $accountId,
        public string $state,
        public ?string $orderId,
        /** The end of the period it follows. */
        public \DateTimeImmutable $termStart,
        public BillingCycle $cycle,
        public \DateTimeImmutable $activatedAt,
    ) {
    }

    /** HO-47: from where the last period ended, whenever it is paid. */
    public function termEnd(): \DateTimeImmutable
    {
        return $this->cycle->endsAfter($this->termStart, (int) $this->activatedAt->format('j'));
    }
}
