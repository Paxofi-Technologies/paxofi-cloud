<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\DuplicateHostingServer;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;

final class InMemoryHostingServers implements HostingServerStore
{
    /** @var array<string, HostingServer> */
    public array $servers = [];

    public function all(): array
    {
        return array_values($this->servers);
    }

    public function find(string $id): ?HostingServer
    {
        return $this->servers[$id] ?? null;
    }

    public function add(HostingServer $server, string $by, \DateTimeImmutable $at): void
    {
        foreach ($this->servers as $other) {
            if ($other->name === $server->name || $other->hostName === $server->hostName) {
                throw new DuplicateHostingServer();
            }
        }
        $this->servers[$server->id] = $server;
    }

    public function change(string $id, string $name, int $maxAccounts, int $maxDiskPercent, int $diskGb, string $by, \DateTimeImmutable $at): void
    {
        $s = $this->servers[$id];
        $this->servers[$id] = new HostingServer($id, $name, $s->hostName, $s->state, $maxAccounts, $maxDiskPercent, $s->reading, $s->readAt, $s->triedAt, $s->lastCode, $diskGb);
    }

    public function move(string $id, ServerState $from, ServerState $to, string $by, \DateTimeImmutable $at): bool
    {
        $s = $this->servers[$id];
        if ($s->state !== $from) {
            return false;
        }
        $this->servers[$id] = new HostingServer($id, $s->name, $s->hostName, $to, $s->maxAccounts, $s->maxDiskPercent, $s->reading, $s->readAt, $s->triedAt, $s->lastCode, $s->diskGb);

        return true;
    }

    public function recordReading(string $id, ServerReading $reading, \DateTimeImmutable $at): void
    {
        $s = $this->servers[$id];
        $this->servers[$id] = new HostingServer($id, $s->name, $s->hostName, $s->state, $s->maxAccounts, $s->maxDiskPercent, $reading, $at, $at, null, $s->diskGb);
    }

    public function recordFailure(string $id, string $code, \DateTimeImmutable $at): void
    {
        $s = $this->servers[$id];
        $this->servers[$id] = new HostingServer($id, $s->name, $s->hostName, $s->state, $s->maxAccounts, $s->maxDiskPercent, $s->reading, $s->readAt, $at, $code, $s->diskGb);
    }
}
