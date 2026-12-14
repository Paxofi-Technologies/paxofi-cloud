<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

use PaxofiCloud\Domain\Domains\RenewalWindow;

/** One renewal as sent to a registrar: the domain, the years and the expiry we recorded before it (PV-145). */
final readonly class RenewalRequest
{
    /** Our dates come from our clock and some registries add the year to the grace date. */
    public const int TOLERANCE_DAYS = 31;

    public function __construct(
        public string $domain,
        public int $years,
        public \DateTimeImmutable $expiresBefore,
    ) {
    }

    public function newExpiry(): \DateTimeImmutable
    {
        return RenewalWindow::renewedUntil($this->expiresBefore, $this->years);
    }

    /** PV-145: the registrar's expiry shows this renewal has happened. */
    public function confirmedBy(\DateTimeImmutable $registrarExpiry): bool
    {
        return $registrarExpiry > $this->newExpiry()->modify('-' . self::TOLERANCE_DAYS . ' days');
    }
}
