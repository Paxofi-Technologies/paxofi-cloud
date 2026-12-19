<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A transfer code read from the registrar, or why it could not be read (PV-278). The code is never printed. */
final readonly class TransferCodeRead
{
    private const string CODE = '/^[\x21-\x7E]{6,64}$/D';

    private function __construct(#[\SensitiveParameter] private ?string $code, public ?JobOutcome $problem)
    {
    }

    public static function code(#[\SensitiveParameter] string $code): self
    {
        if (preg_match(self::CODE, $code) !== 1) {
            return new self(null, JobOutcome::needsStaff('auth_code_unreadable'));
        }

        return new self($code, null);
    }

    public static function problem(JobOutcome $outcome): self
    {
        if ($outcome->result === JobOutcome::SUCCEEDED || $outcome->result === JobOutcome::WAITING) {
            throw new \InvalidArgumentException('A problem is not a success.');
        }

        return new self(null, $outcome);
    }

    public function value(): ?string
    {
        return $this->code;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['code' => $this->code === null ? null : '[hidden]', 'problem' => $this->problem];
    }
}
