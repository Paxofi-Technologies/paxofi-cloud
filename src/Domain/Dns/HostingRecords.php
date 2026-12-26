<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostedSite;

/** The records that send a domain's website, and if wanted its email, to our hosting (THREAT-MODEL-HOSTING.md HO-21, HO-38, HO-79). */
final readonly class HostingRecords
{
    private const int MAIL_PRIORITY = 0;

    public DnsRecord $site;
    public DnsRecord $www;
    /** Null when the email stays where it is. */
    public ?DnsRecord $mail;
    /** The signing key (DKIM); null when the email stays where it is or the server has no key. */
    public ?DnsRecord $key;
    /** Who the domain's sender rule (SPF) must allow; null when the email stays where it is or the server has not said. */
    public ?HostedMail $sender;

    /** @throws DnsRecordInvalid */
    public function __construct(string $zone, HostedSite $hosted, bool $mail)
    {
        $this->site = DnsRecord::parse(['type' => 'A', 'value' => $hosted->address], $zone);
        $this->www = DnsRecord::parse(['name' => 'www', 'type' => 'A', 'value' => $hosted->address], $zone);
        $this->mail = $mail ? self::mailRecord($zone) : null;
        $this->sender = $mail ? $hosted->mail : null;
        $key = $this->sender?->key;
        $this->key = $key === null ? null : DnsRecord::parse(['name' => HostedMail::KEY_NAME, 'type' => 'TXT', 'value' => $key], $zone);
    }

    public static function mailRecord(string $zone): DnsRecord
    {
        return DnsRecord::parse(['type' => 'MX', 'priority' => self::MAIL_PRIORITY, 'value' => $zone], $zone);
    }
}
