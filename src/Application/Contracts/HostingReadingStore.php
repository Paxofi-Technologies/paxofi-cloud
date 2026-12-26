<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\DueHostingReading;
use PaxofiCloud\Application\Hosting\HostingReading;
use PaxofiCloud\Domain\Hosting\HostedSite;

/** The last reading of each hosting account (THREAT-MODEL-HOSTING.md HO-19, HO-36). */
interface HostingReadingStore
{
    /** The active account whose reading is due longest, or null. */
    public function due(\DateTimeImmutable $now, bool $simulated): ?DueHostingReading;

    public function save(string $serviceId, HostingReading $reading): void;

    /** @return array<string, HostingReading> by service ID, for the account's active services */
    public function forAccount(string $accountId): array;

    /** What the DNS of the account's active hosting for this domain should say, or null when there is none or it was never read. */
    public function site(string $accountId, string $domain): ?HostedSite;

    /** Looks at the domain again at this time, if that is sooner. */
    public function checkBy(string $accountId, string $domain, \DateTimeImmutable $at): void;
}
