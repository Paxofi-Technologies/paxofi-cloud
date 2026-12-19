<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\TransferIn\DomainTransferInStore;
use PaxofiCloud\Application\Domains\TransferIn\TransferInView;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInLine;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStore;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferredDomain;

/** Transfers in kept in memory, with the same rules as MySQL: a code is kept or purged, a domain recorded once per line. */
final class InMemoryDomainTransfersIn implements DomainTransferInStore, TransferInStore
{
    /** @var array<string, string> name => holding account */
    public array $holders = [];
    /** @var list<string> names with an open transfer */
    public array $open = [];
    /** @var list<TransferInView> */
    public array $views = [];
    /** @var array<string, TransferInLine> "order:line" => line */
    public array $lines = [];
    /** @var array<string, \DateTimeImmutable> */
    public array $purged = [];
    /** @var list<TransferredDomain> */
    public array $recorded = [];
    public int $abandoned = 0;
    public ?int $lastUnsentDays = null;

    public function holder(string $name): ?string
    {
        return $this->holders[$name] ?? null;
    }

    public function openTransfer(string $name): bool
    {
        return in_array($name, $this->open, true);
    }

    public function transfers(string $accountId, \DateTimeImmutable $since, int $limit): array
    {
        return array_slice(array_values(array_filter($this->views, static fn (TransferInView $v): bool => $v->placedAt >= $since)), 0, $limit);
    }

    public function add(TransferInLine $line): void
    {
        $this->lines[$line->orderId() . ':' . $line->lineNo()] = $line;
    }

    public function line(string $orderId, int $lineNo): ?TransferInLine
    {
        return $this->lines[$orderId . ':' . $lineNo] ?? null;
    }

    public function markSent(string $orderId, int $lineNo, \DateTimeImmutable $at): void
    {
        $line = $this->line($orderId, $lineNo);
        if ($line !== null && $line->sentAt === null) {
            $this->add(new TransferInLine($line->line, $line->sealedAuthCode, $at, $line->recorded));
        }
    }

    public function record(TransferredDomain $domain): void
    {
        $line = $this->line($domain->orderId, $domain->lineNo);
        if ($line === null || $line->recorded) {
            return;
        }
        $this->recorded[] = $domain;
        $this->add(new TransferInLine($line->line, null, $line->sentAt, true));
        $this->purged[$domain->orderId . ':' . $domain->lineNo] = $domain->transferredAt;
    }

    public function purgeCode(string $orderId, int $lineNo, \DateTimeImmutable $at): void
    {
        $line = $this->line($orderId, $lineNo);
        if ($line !== null && $line->sealedAuthCode !== null) {
            $this->add(new TransferInLine($line->line, null, $line->sentAt, $line->recorded));
            $this->purged[$orderId . ':' . $lineNo] = $at;
        }
    }

    public function purgeAbandoned(\DateTimeImmutable $now, int $unsentDays): int
    {
        $this->lastUnsentDays = $unsentDays;

        return $this->abandoned;
    }
}
