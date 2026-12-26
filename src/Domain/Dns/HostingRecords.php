<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/** The records that send a domain's website, and if wanted its email, to our hosting (THREAT-MODEL-HOSTING.md HO-21, HO-38). */
final readonly class HostingRecords
{
    private const int MAIL_PRIORITY = 0;

    public DnsRecord $site;
    public DnsRecord $www;
    /** Null when the email stays where it is. */
    public ?DnsRecord $mail;

    /** @throws DnsRecordInvalid */
    public function __construct(string $zone, string $address, bool $mail)
    {
        $this->site = DnsRecord::parse(['type' => 'A', 'value' => $address], $zone);
        $this->www = DnsRecord::parse(['name' => 'www', 'type' => 'A', 'value' => $address], $zone);
        $this->mail = $mail ? self::mailRecord($zone) : null;
    }

    public static function mailRecord(string $zone): DnsRecord
    {
        return DnsRecord::parse(['type' => 'MX', 'priority' => self::MAIL_PRIORITY, 'value' => $zone], $zone);
    }
}
