<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Domain\Hosting\SiteDns;

/** What is known about one account: its usage, where its domain points and its certificate, each with its own time (THREAT-MODEL-HOSTING.md HO-19 to HO-21). */
final readonly class HostingReading
{
    /** Two readings missed: the page says the numbers are old (HO-19). */
    public const int OLD_SECONDS = 46_800;

    public function __construct(
        public \DateTimeImmutable $nextAt,
        public ?\DateTimeImmutable $usageTriedAt = null,
        public ?string $usageCode = null,
        public ?HostingUsage $usage = null,
        public ?\DateTimeImmutable $usageReadAt = null,
        public ?SiteDns $dns = null,
        public ?\DateTimeImmutable $dnsCheckedAt = null,
        public ?SiteCertificate $certificate = null,
        public ?\DateTimeImmutable $certificateCheckedAt = null,
        public ?\DateTimeImmutable $certificateAskedAt = null,
        /** What the domain's email needs in its DNS (HO-79). */
        public ?HostedMail $mail = null,
    ) {
    }

    /** @return array{usage: ?array<string, int|string|bool|null>, site: ?array<string, string|array{spf: string, dkim: ?string}|null>} as the customer sees it; never a fault code */
    public function toArray(\DateTimeImmutable $now): array
    {
        $usage = $this->usage;

        return [
            'usage' => $usage === null || $this->usageReadAt === null ? null : [
                'disk_mb' => $usage->diskMb,
                'disk_limit_mb' => $usage->diskLimitMb,
                'bandwidth_mb' => $usage->bandwidthMb,
                'bandwidth_limit_mb' => $usage->bandwidthLimitMb,
                'mailboxes' => $usage->mailboxes,
                'databases' => $usage->databases,
                'websites' => $usage->extraDomains === null ? null : 1 + $usage->extraDomains,
                'read_at' => $this->usageReadAt->format(\DATE_ATOM),
                'old' => $now->getTimestamp() - $this->usageReadAt->getTimestamp() > self::OLD_SECONDS,
            ],
            'site' => $usage === null || $this->dns === null ? null : [
                'address' => $usage->address,
                'mail' => $this->mail === null ? null : ['spf' => $this->mail->senderRule(), 'dkim' => $this->mail->key],
                'dns' => $this->dns->value,
                'checked_at' => $this->dnsCheckedAt?->format(\DATE_ATOM),
                'certificate' => $this->certificate?->state,
                'certificate_issuer' => $this->certificate?->issuer,
                'certificate_expires_at' => $this->certificate?->expiresAt?->format(\DATE_ATOM),
            ],
        ];
    }
}
