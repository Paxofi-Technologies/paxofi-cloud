<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Domains;

/**
 * When a customer may ask staff to restore a domain
 * (THREAT-MODEL-PROVISIONING.md PV-228): in redemption always, and in grace
 * when the holding registrar does not renew online after expiry.
 */
final class RestoreOffer
{
    /** PV-159, PV-192, PV-200: registrars that renew only before expiry (reactivation or a late fee after it). */
    public const array RENEWS_BEFORE_EXPIRY_ONLY = ['namecheap', 'dynadot', 'go54'];

    public static function renewsAfterExpiry(string $registrar): bool
    {
        return !in_array($registrar, self::RENEWS_BEFORE_EXPIRY_ONLY, true);
    }

    /** @param string $state a RenewalWindow state */
    public static function offered(string $registrar, string $state): bool
    {
        return $state === RenewalWindow::REDEMPTION || ($state === RenewalWindow::GRACE && !self::renewsAfterExpiry($registrar));
    }
}
