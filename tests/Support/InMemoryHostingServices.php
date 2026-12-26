<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingServiceLine;
use PaxofiCloud\Domain\Hosting\ServiceState;

final class InMemoryHostingServices implements HostingServiceStore
{
    /** @var array<string, HostingServiceLine> "order:line" */
    public array $lines = [];
    /** @var array<string, HostingService> by id */
    public array $services = [];
    /** @var array<string, \DateTimeImmutable> by id */
    public array $paidUntil = [];
    /** @var list<string> answers reserve() gives before it stores anything */
    public array $refusals = [];

    public function line(string $orderId, int $lineNo): ?HostingServiceLine
    {
        return $this->lines[$orderId . ':' . $lineNo] ?? null;
    }

    public function forLine(string $orderId, int $lineNo): ?HostingService
    {
        foreach ($this->services as $service) {
            if ($service->orderId === $orderId && $service->lineNo === $lineNo && $service->state !== ServiceState::Abandoned) {
                return $service;
            }
        }

        return null;
    }

    public function reserve(HostingService $service, \DateTimeImmutable $at): string
    {
        $refusal = array_shift($this->refusals);
        if ($refusal === self::DOMAIN_TAKEN || $refusal === self::USER_TAKEN) {
            return $refusal;
        }
        $this->services[$service->id] = $service;

        return self::RESERVED;
    }

    public function activate(string $id, \DateTimeImmutable $paidUntil, \DateTimeImmutable $at): bool
    {
        if ($this->services[$id]->state !== ServiceState::Creating) {
            return false;
        }
        $this->state($id, ServiceState::Active);
        $this->paidUntil[$id] = $paidUntil;

        return true;
    }

    public function state(string $id, ServiceState $state): void
    {
        $s = $this->services[$id];
        $this->services[$id] = new HostingService($s->id, $s->accountId, $s->orderId, $s->lineNo, $s->domain, $s->planId, $s->package, $s->cycle, $s->serverId, $s->userName, $state, $s->simulated);
    }

    public function liveCounts(): array
    {
        return array_count_values(array_map(static fn (HostingService $s): string => $s->serverId, array_values($this->services)));
    }

    /** @phpstan-ignore impureMethod.pure (the real store reads what others write) */
    public function find(string $accountId, string $id): ?HostingService
    {
        $service = $this->services[$id] ?? null;

        return $service?->accountId === $accountId ? $service : null;
    }

    public function listFor(string $accountId): array
    {
        return [];
    }

    public function search(string $domain, int $limit): array
    {
        return [];
    }
}
