<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * What a registrar says about a transfer in (PV-266): pending, completed
 * (with the expiry it holds), rejected, not found, or a problem reading it
 * (an already classified retry or needs_staff outcome).
 */
final readonly class TransferInStatus
{
    public const string PENDING = 'pending';
    public const string COMPLETED = 'completed';
    public const string REJECTED = 'rejected';
    public const string NOT_FOUND = 'not_found';
    public const string PROBLEM = 'problem';

    private function __construct(
        public string $state,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?JobOutcome $problem = null,
    ) {
    }

    public static function pending(): self
    {
        return new self(self::PENDING);
    }

    /** A completed transfer; the expiry is null when the registrar did not give a readable one (PV-267). */
    public static function completed(?\DateTimeImmutable $expiresAt): self
    {
        return new self(self::COMPLETED, $expiresAt);
    }

    public static function rejected(): self
    {
        return new self(self::REJECTED);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /** A status that could not be read: the outcome to report (retry, uncertain retry or needs_staff). */
    public static function problem(JobOutcome $outcome): self
    {
        if ($outcome->result === JobOutcome::SUCCEEDED || $outcome->result === JobOutcome::WAITING) {
            throw new \InvalidArgumentException('A status problem cannot be a success.');
        }

        return new self(self::PROBLEM, null, $outcome);
    }
}
