<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** An ended service whose files are still on the server (THREAT-MODEL-HOSTING.md HO-82 to HO-85). */
final readonly class HostingClosure
{
    public function __construct(
        public string $id,
        /** The last paid period. */
        public HostingTerm $term,
        public \DateTimeImmutable $keptUntil,
        /** Staff keep it longer. */
        public bool $held,
        /** Staff had stopped it before it ended, and that was not lifted. */
        public bool $stopped,
        /** The renewal that brings it back, and its state. */
        public ?string $comebackId,
        public ?string $comebackState,
    ) {
    }

    /** HO-85: once, while the files are kept, and not while staff have stopped it. */
    public function mayComeBack(\DateTimeImmutable $now): bool
    {
        return !$this->stopped && ($this->held || $now < $this->keptUntil) && ($this->comebackId === null || $this->comebackState === HostingRenewal::MAKING);
    }
}
