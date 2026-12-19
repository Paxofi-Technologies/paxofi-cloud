<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Domain\Money\Currency;

/**
 * A paid transfer-in line as the handler reads it (PV-265): the line with the
 * invoice's frozen bill-to (as a registration line, for the registrant), the
 * sealed transfer code while it is kept, when the transfer was sent, and
 * whether its domain is already recorded.
 */
final readonly class TransferInLine
{
    public function __construct(
        public RegistrationLine $line,
        /** PV-261: sealed to the provider worker's key; null once purged (PV-262). */
        public ?string $sealedAuthCode,
        public ?\DateTimeImmutable $sentAt,
        /** PV-267: a domain is already recorded for this line. */
        public bool $recorded,
    ) {
    }

    public function orderId(): string
    {
        return $this->line->orderId;
    }

    public function lineNo(): int
    {
        return $this->line->lineNo;
    }

    public function domain(): string
    {
        return $this->line->domain;
    }

    public function registrar(): string
    {
        return $this->line->registrar;
    }

    public function currency(): Currency
    {
        return $this->line->currency;
    }
}
