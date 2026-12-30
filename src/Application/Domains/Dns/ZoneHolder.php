<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** A domain whose DNS zone we keep: one registered with us, or one registered elsewhere (THREAT-MODEL-PROVISIONING.md PV-405). */
interface ZoneHolder
{
    public string $id { get; }
    public string $accountId { get; }
    public string $name { get; }

    /** Why its records cannot be changed now, as a fixed code; null when they can. */
    public function zoneUnavailable(\DateTimeImmutable $now): ?string;

    /** Whether its records can be changed now and are the ones its visitors use, or will be once its name servers are ours. */
    public function zoneAnswers(\DateTimeImmutable $now): bool;
}
