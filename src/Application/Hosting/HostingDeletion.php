<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** An approved deletion of an ended account (THREAT-MODEL-HOSTING.md HO-86). */
final readonly class HostingDeletion
{
    /**
     * @param \DateTimeImmutable|null $suspendedAt when its server was last seen to have it suspended, for the reasons still open
     * @param \DateTimeImmutable|null $sentAt when the server was asked to delete it
     * @param bool $pointsHere the domain pointed to our server at the last look
     */
    public function __construct(
        public string $id,
        public HostingService $service,
        public string $approvedBy,
        public ?\DateTimeImmutable $suspendedAt,
        public ?\DateTimeImmutable $sentAt,
        public bool $pointsHere,
    ) {
    }
}
