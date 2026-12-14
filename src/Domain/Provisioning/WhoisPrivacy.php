<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/**
 * The customer's choice for one domain line: whether their contact details
 * are hidden from the public WHOIS and RDAP directory
 * (THREAT-MODEL-PROVISIONING.md PV-102 to PV-106). Private is the default.
 */
enum WhoisPrivacy: string
{
    case Private = 'private';
    case Public = 'public';

    /**
     * PV-104, PV-106: the registrars with a free privacy option we send. go54
     * is not here: its ID protection is a paid service (R-23).
     */
    public const array FREE_PRIVACY = ['domainnameapi', 'namecheap', 'dynadot', 'spaceship'];

    /**
     * PV-113, PV-120: the registrars whose privacy call is built, so privacy
     * can be changed after registration (Dynadot by PV-130). Namecheap waits
     * for its documentation (R-27); go54 has no free privacy (R-23).
     */
    public const array CHANGEABLE = ['domainnameapi', 'dynadot', 'spaceship'];

    /** A line stored before the choice existed is registered as private (PV-102). */
    public static function ofStored(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Private;
    }

    /** PV-104: offered when the registrar has free privacy and staff have not switched it off. */
    public static function offered(string $registrar, bool $extensionOffers): bool
    {
        return $extensionOffers && in_array($registrar, self::FREE_PRIVACY, true);
    }

    /** PV-113: why a registered domain's privacy can or cannot be changed; null when it can. */
    public static function unchangeableReason(string $registrar, string $tld, bool $extensionOffers): ?string
    {
        return match (true) {
            self::byRegistry($tld) => 'registry',
            !in_array($registrar, self::CHANGEABLE, true) => 'registrar',
            !$extensionOffers => 'extension',
            default => null,
        };
    }

    /**
     * PV-112: the .ng registry hides registrant details for every name under
     * `ng` (`ng`, `com.ng`, ...), whichever registrar holds it.
     */
    public static function byRegistry(string $tld): bool
    {
        $labels = explode('.', strtolower($tld));

        return end($labels) === 'ng';
    }
}
