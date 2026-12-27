<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\EmailRetentionStore;
use PaxofiCloud\Application\Email\RetentionBatch;

/** Hands out scripted batches and records each cutoff it was asked for. */
final class ScriptedRetentionStore implements EmailRetentionStore
{
    /** @var list<\DateTimeImmutable> */
    public array $sentCutoffs = [];
    /** @var list<\DateTimeImmutable> */
    public array $deadCutoffs = [];

    /**
     * @param list<RetentionBatch> $sent
     * @param list<RetentionBatch> $dead
     */
    public function __construct(private array $sent, private array $dead, private ?int $failSentAfter = null)
    {
    }

    public function deleteSentBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        if ($this->failSentAfter !== null && count($this->sentCutoffs) >= $this->failSentAfter) {
            throw new \RuntimeException('lock wait timeout');
        }
        $this->sentCutoffs[] = $cutoff;

        return array_shift($this->sent) ?? new RetentionBatch(0, 0);
    }

    public function deleteNoticesBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        return new RetentionBatch(0, 0);
    }

    public function deleteDeadBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        $this->deadCutoffs[] = $cutoff;

        return array_shift($this->dead) ?? new RetentionBatch(0, 0);
    }
}
