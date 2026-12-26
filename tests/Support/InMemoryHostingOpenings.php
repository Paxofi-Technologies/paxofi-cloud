<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingOpeningStore;
use PaxofiCloud\Application\Hosting\HostingOpening;

final class InMemoryHostingOpenings implements HostingOpeningStore
{
    /** @var array<string, HostingOpening> */
    public array $openings = [];

    public function add(HostingOpening $opening): void
    {
        $this->openings[$opening->id] = $opening;
    }

    public function due(\DateTimeImmutable $since, int $limit): array
    {
        return array_slice(array_values(array_filter($this->openings, static fn (HostingOpening $o): bool => $o->answeredAt === null && $o->requestedAt > $since)), 0, $limit);
    }

    public function answer(string $id, string $code, ?string $sealedLink, \DateTimeImmutable $at): void
    {
        $o = $this->openings[$id];
        $this->openings[$id] = new HostingOpening($o->id, $o->serviceId, $o->accountId, $o->identityId, $o->app, $o->publicKey, $o->requestedAt, $at, $code, $sealedLink);
    }

    public function find(string $identityId, string $accountId, string $id): ?HostingOpening
    {
        $o = $this->openings[$id] ?? null;

        return $o?->identityId === $identityId && $o->accountId === $accountId ? $o : null;
    }

    public function delete(string $id): bool
    {
        $there = isset($this->openings[$id]);
        unset($this->openings[$id]);

        return $there;
    }

    public function purge(\DateTimeImmutable $before): void
    {
        $this->openings = array_filter($this->openings, static fn (HostingOpening $o): bool => $o->requestedAt >= $before);
    }
}
