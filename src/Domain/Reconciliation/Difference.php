<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Reconciliation;

/** One difference as a comparison found it. All text is short visible ASCII, whatever the other side sent (RC-T4). */
final readonly class Difference
{
    public string $subject;
    public string $ours;
    public string $theirs;
    public bool $critical;

    public function __construct(public DifferenceKind $kind, string $subject, string $ours, string $theirs, ?bool $critical = null)
    {
        $this->subject = self::plain($subject, 200);
        $this->ours = self::plain($ours, 100);
        $this->theirs = self::plain($theirs, 100);
        $this->critical = $critical ?? $kind->critical();
    }

    private static function plain(string $text, int $max): string
    {
        $clean = trim((string) preg_replace('/[^\x20-\x7E]+/', '?', $text));

        return $clean === '' ? '-' : substr($clean, 0, $max);
    }
}
