<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/**
 * What one account uses, as its server said (THREAT-MODEL-HOSTING.md HO-19).
 * The answer is untrusted input, so nothing outside these bounds is accepted.
 */
final readonly class HostingUsage
{
    /** One pebibyte: more than any server of ours can hold. */
    private const int MAX_MB = 1_073_741_824;
    private const int MAX_COUNT = 1_000_000;

    /**
     * @param ?int $diskLimitMb null for no limit
     * @param int $bandwidthMb this calendar month
     * @param ?int $bandwidthLimitMb null for no limit
     * @param ?int $extraDomains websites besides the account's own domain; null only in a reading saved before they were counted (HO-80)
     * @param string $address the IPv4 address the site is served from
     */
    public function __construct(
        public int $diskMb,
        public ?int $diskLimitMb,
        public int $bandwidthMb,
        public ?int $bandwidthLimitMb,
        public int $mailboxes,
        public int $databases,
        public string $address,
        public ?int $extraDomains = null,
    ) {
        foreach ([$diskMb, $diskLimitMb ?? 0, $bandwidthMb, $bandwidthLimitMb ?? 0] as $size) {
            if ($size < 0 || $size > self::MAX_MB) {
                throw new \InvalidArgumentException('The usage is out of range.');
            }
        }
        foreach ([$mailboxes, $databases, $extraDomains ?? 0] as $count) {
            if ($count < 0 || $count > self::MAX_COUNT) {
                throw new \InvalidArgumentException('The usage is out of range.');
            }
        }
        if (!self::isPublicAddress($address)) {
            throw new \InvalidArgumentException('The server gave no public IPv4 address.');
        }
    }

    public static function isPublicAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
