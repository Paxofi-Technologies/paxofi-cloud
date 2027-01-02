<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingLinkStore;
use PaxofiCloud\Application\Hosting\HostingLink;
use PaxofiCloud\Domain\Hosting\HostedSite;

/** One service's row; which services are due is checked against MySQL in HostingServiceIntegrationTest. */
final class InMemoryHostingLinks implements HostingLinkStore
{
    public ?\DateTimeImmutable $connectedAt = null;
    public ?\DateTimeImmutable $nextAt = null;
    public bool $sender = false;
    public bool $key = false;
    public bool $told = false;
    public bool $here = false;
    public ?string $result = null;

    public function __construct(private readonly HostingLink $first, public HostedSite $site)
    {
    }

    public function due(\DateTimeImmutable $now, bool $simulated, int $limit): array
    {
        if ($this->result !== null || ($this->nextAt !== null && $this->nextAt > $now)) {
            return [];
        }
        $f = $this->first;

        return [new HostingLink($f->serviceId, $f->accountId, $f->orderId, $f->lineNo, $f->domainId, $f->activatedAt, $this->site, $this->here && $this->connectedAt !== null, $this->connectedAt, $this->sender, $this->key, $this->told)];
    }

    public function later(string $serviceId, \DateTimeImmutable $at): void
    {
        $this->nextAt = $at;
    }

    public function connected(string $serviceId, bool $sender, bool $key, \DateTimeImmutable $now, \DateTimeImmutable $nextAt): void
    {
        $this->connectedAt ??= $now;
        [$this->sender, $this->key, $this->nextAt] = [$sender, $key, $nextAt];
    }

    public function tell(string $serviceId, \DateTimeImmutable $now): bool
    {
        [$first, $this->told] = [!$this->told, true];

        return $first;
    }

    public function finish(string $serviceId, string $result, \DateTimeImmutable $now): void
    {
        $this->result = $result;
    }
}
