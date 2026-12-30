<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Domain\Reconciliation\Difference;

/** A complete comparison (THREAT-MODEL-RECONCILIATION.md RC-8). */
final readonly class Comparison
{
    public const int MAX_DIFFERENCES = 500;

    /** @var list<Difference> the serious ones first, never more than are listed (RC-T8) */
    public array $differences;
    public bool $cutOff;

    /**
     * @param list<Difference> $found
     * @param int $compared how many payments, domains or accounts were looked at
     * @param bool $closesOthers whether a row it did not find is solved (RC-9)
     * @param string|null $remark a code for what was left out although the comparison counts
     */
    public function __construct(array $found, public int $compared, public bool $closesOthers, public ?string $remark = null)
    {
        usort($found, static fn (Difference $a, Difference $b): int => $b->critical <=> $a->critical);
        $this->cutOff = count($found) > self::MAX_DIFFERENCES;
        $this->differences = array_slice($found, 0, self::MAX_DIFFERENCES);
    }
}
