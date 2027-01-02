<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingLink;

/** Which domains still have to be connected to the hosting bought with them (THREAT-MODEL-HOSTING.md HO-99 to HO-101). */
interface HostingLinkStore
{
    public const string CONNECTED = 'connected';
    /** HO-100: the customer had already added a website or email record. */
    public const string LEFT_ALONE = 'left_alone';
    /** HO-101: not possible within a week. */
    public const string GAVE_UP = 'gave_up';

    /**
     * Active hosting whose domain was registered by the same order for the same
     * account, whose server has given its address, and that is not finished.
     *
     * @return list<HostingLink>
     */
    public function due(\DateTimeImmutable $now, bool $simulated, int $limit): array;

    /** Looks at this service again at this time. */
    public function later(string $serviceId, \DateTimeImmutable $at): void;

    /** The records are in the domain's zone: which of the two email records are done with, and when to look again. */
    public function connected(string $serviceId, bool $sender, bool $key, \DateTimeImmutable $now, \DateTimeImmutable $nextAt): void;

    /** Claims the one email to the customer; false when it was claimed before. */
    public function tell(string $serviceId, \DateTimeImmutable $now): bool;

    /** @param self::CONNECTED|self::LEFT_ALONE|self::GAVE_UP $result */
    public function finish(string $serviceId, string $result, \DateTimeImmutable $now): void;
}
