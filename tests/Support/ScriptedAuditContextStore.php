<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AuditContextStore;

/** Hands out scripted batch sizes and records each cutoff it was asked for. */
final class ScriptedAuditContextStore implements AuditContextStore
{
    /** @var list<\DateTimeImmutable> */
    public array $cutoffs = [];

    /** @param list<int> $batches */
    public function __construct(private array $batches = [], private ?int $failAfter = null)
    {
    }

    public function deleteContextBefore(\DateTimeImmutable $cutoff): int
    {
        if ($this->failAfter !== null && count($this->cutoffs) >= $this->failAfter) {
            throw new \RuntimeException('lock wait timeout');
        }
        $this->cutoffs[] = $cutoff;

        return array_shift($this->batches) ?? 0;
    }
}
