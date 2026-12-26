<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** What a package allows (THREAT-MODEL-HOSTING.md HO-41, HO-80). Null: no limit. */
final readonly class PackageLimits
{
    public const string OVER_DISK = 'over_disk';
    public const string OVER_TRAFFIC = 'over_traffic';
    public const string OVER_MAILBOXES = 'over_mailboxes';
    public const string OVER_DATABASES = 'over_databases';
    public const string OVER_WEBSITES = 'over_websites';

    /** @param ?int $extraDomains websites besides the account's own domain */
    public function __construct(public ?int $diskMb, public ?int $bandwidthMb, public ?int $mailboxes, public ?int $databases, public ?int $extraDomains)
    {
        foreach ([$diskMb, $bandwidthMb, $mailboxes, $databases, $extraDomains] as $limit) {
            if ($limit !== null && ($limit < 0 || $limit > 1_000_000_000)) {
                throw new \InvalidArgumentException('Package limits are out of range.');
            }
        }
    }

    /** @return self::OVER_*|null the first limit this use is above */
    public function exceededBy(HostingUsage $usage): ?string
    {
        return match (true) {
            $this->diskMb !== null && $usage->diskMb > $this->diskMb => self::OVER_DISK,
            $this->bandwidthMb !== null && $usage->bandwidthMb > $this->bandwidthMb => self::OVER_TRAFFIC,
            $this->mailboxes !== null && $usage->mailboxes > $this->mailboxes => self::OVER_MAILBOXES,
            $this->databases !== null && $usage->databases > $this->databases => self::OVER_DATABASES,
            // Not counted is not the same as none.
            $this->extraDomains !== null && ($usage->extraDomains === null || $usage->extraDomains > $this->extraDomains) => self::OVER_WEBSITES,
            default => null,
        };
    }
}
