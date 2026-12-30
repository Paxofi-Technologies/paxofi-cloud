<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

/** Why a request on the Reconciliation page was not done (THREAT-MODEL-RECONCILIATION.md RC-9, RC-10). */
final class ReconciliationRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string NOT_FOUND = 'difference_not_found';
    public const string CHANGED = 'difference_changed';
    public const string TOO_SOON = 'compared_too_soon';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfter = 0)
    {
        parent::__construct('Reconciliation request refused: ' . $reason);
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::INVALID => 422,
            self::NOT_FOUND => 404,
            self::TOO_SOON => 429,
            default => 409,
        };
    }
}
