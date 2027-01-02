<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;

/** The pool of hosting servers (THREAT-MODEL-HOSTING.md HO-2). Servers are never deleted. */
interface HostingServerStore
{
    /** @return list<HostingServer> by name */
    public function all(): array;

    public function find(string $id): ?HostingServer;

    /** @throws DuplicateHostingServer when the name or host name is taken */
    public function add(HostingServer $server, string $by, \DateTimeImmutable $at): void;

    /** @throws DuplicateHostingServer when the name is taken */
    public function change(string $id, string $name, int $maxAccounts, int $maxDiskPercent, int $diskGb, string $by, \DateTimeImmutable $at): void;

    /** False when the state was no longer $from. */
    public function move(string $id, ServerState $from, ServerState $to, string $by, \DateTimeImmutable $at): bool;

    public function recordReading(string $id, ServerReading $reading, \DateTimeImmutable $at): void;

    /** Keeps the last good reading; only the attempt and its code change. */
    public function recordFailure(string $id, string $code, \DateTimeImmutable $at): void;
}
