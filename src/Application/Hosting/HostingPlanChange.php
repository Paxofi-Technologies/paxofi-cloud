<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** One change of plan (THREAT-MODEL-HOSTING.md HO-41): the plan as it was named on the day, and how far it is. */
final readonly class HostingPlanChange
{
    public const string CHECKING = 'checking';
    public const string FITS = 'fits';
    public const string REFUSED = 'refused';
    public const string ORDERED = 'ordered';
    public const string APPLYING = 'applying';
    public const string CREDITING = 'crediting';
    public const string DONE = 'done';
    public const string FAILED = 'failed';
    public const string CANCELLED = 'cancelled';

    /** @param self::* $state */
    public function __construct(
        public string $id,
        public string $serviceId,
        public string $identityId,
        public string $fromPackage,
        public string $planId,
        public string $planName,
        public string $package,
        public string $state,
        public ?string $code,
        public \DateTimeImmutable $requestedAt,
        public ?string $orderId = null,
        public ?string $invoiceNumber = null,
        public int $tries = 0,
    ) {
    }
}
