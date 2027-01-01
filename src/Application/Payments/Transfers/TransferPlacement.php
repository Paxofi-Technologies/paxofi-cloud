<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/** What became of a verified transfer (THREAT-MODEL-PAYMENTS.md BT-6, BT-7, BT-9). */
final readonly class TransferPlacement
{
    public const string CREDITED = 'credited';
    public const string UNPLACED = 'unplaced';
    /** Another check already decided it. */
    public const string ALREADY = 'already';

    /** Fixed reasons a transfer could not be placed (BT-9). */
    public const array REASONS = ['not_transfer', 'currency', 'unknown_customer', 'other_account', 'duplicate', 'malformed', 'account_currency'];

    private function __construct(
        public string $outcome,
        public ?string $reason = null,
        public ?string $accountId = null,
        public ?string $attemptId = null,
        public ?string $attemptReference = null,
        public ?string $topUpNumber = null,
        /** BT-7: credited although above a TF-3 limit or the ceiling. */
        public bool $overLimit = false,
    ) {
    }

    public static function credited(string $accountId, string $attemptId, string $attemptReference, string $topUpNumber, bool $overLimit): self
    {
        return new self(self::CREDITED, null, $accountId, $attemptId, $attemptReference, $topUpNumber, $overLimit);
    }

    public static function unplaced(string $reason, ?string $accountId = null): self
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown transfer reason.');
        }

        return new self(self::UNPLACED, $reason, $accountId);
    }

    public static function already(): self
    {
        return new self(self::ALREADY);
    }
}
