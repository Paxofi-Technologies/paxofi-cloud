<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Hosting\DueHostingReading;
use PaxofiCloud\Application\Hosting\HostingReading;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostedSite;
use PaxofiCloud\Domain\Hosting\ServiceState;

/** MysqlHostingReadingStore is checked against MySQL in HostingServiceIntegrationTest. */
final class InMemoryHostingReadings implements HostingReadingStore
{
    /** @var array<string, HostingReading> by service ID */
    public array $readings = [];
    /** @var array<string, string> "account:domain" => address */
    public array $addresses = [];
    public ?HostedMail $mail = null;
    /** @var list<array{string, string}> */
    public array $soon = [];

    public function __construct(private readonly InMemoryHostingServices $services, private readonly \DateTimeImmutable $activatedAt)
    {
    }

    public function due(\DateTimeImmutable $now, bool $simulated): ?DueHostingReading
    {
        foreach ($this->services->services as $s) {
            $last = $this->readings[$s->id] ?? null;
            if ($s->state === ServiceState::Active && $s->simulated === $simulated && ($last === null || $last->nextAt <= $now)) {
                return new DueHostingReading($s->id, $s->serverId, $s->userName, $s->domain, $this->activatedAt, $last);
            }
        }

        return null;
    }

    public function save(string $serviceId, HostingReading $reading): void
    {
        $this->readings[$serviceId] = $reading;
    }

    public function forAccount(string $accountId): array
    {
        return array_filter($this->readings, fn (string $id): bool => $this->services->services[$id]->accountId === $accountId, ARRAY_FILTER_USE_KEY);
    }

    public function site(string $accountId, string $domain): ?HostedSite
    {
        $address = $this->addresses[$accountId . ':' . $domain] ?? null;

        return $address === null ? null : new HostedSite($address, $this->mail);
    }

    public function checkBy(string $accountId, string $domain, \DateTimeImmutable $at): void
    {
        $this->soon[] = [$domain, $at->format('H:i')];
    }
}
