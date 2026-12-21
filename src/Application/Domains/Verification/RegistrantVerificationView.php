<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Verification;

/**
 * What My domains says about the registrant's ICANN email verification
 * (THREAT-MODEL-PROVISIONING.md PV-331): confirmed, waiting (with the date
 * the registrar's 15 days end), or not confirmed after them. Waiting is also
 * shown where the registrar does not report the status, with the date only.
 */
final readonly class RegistrantVerificationView
{
    public const string CONFIRMED = 'confirmed';
    public const string WAITING = 'waiting';
    public const string NOT_CONFIRMED = 'not_confirmed';

    private function __construct(
        public string $state,
        public \DateTimeImmutable $confirmBy,
    ) {
    }

    /** Null for an unknown state, so a new state in the query never reaches the page unchecked. */
    public static function of(?string $state, \DateTimeImmutable $confirmBy): ?self
    {
        return in_array($state, [self::CONFIRMED, self::WAITING, self::NOT_CONFIRMED], true) ? new self($state, $confirmBy) : null;
    }

    /** @return array{state: string, confirm_by: ?string} */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'confirm_by' => $this->state === self::CONFIRMED ? null : $this->confirmBy->format(\DATE_ATOM),
        ];
    }
}
