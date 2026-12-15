<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsRecordInvalid;
use PaxofiCloud\Domain\Dns\DnsZoneRules;
use PaxofiCloud\Domain\Dns\RecordType;
use PHPUnit\Framework\TestCase;

/** Each record type is checked before it is stored (domain management threat model DM-14, DM-15; DM-T8). */
final class DnsRecordTest extends TestCase
{
    private const string ZONE = 'example.com';

    /** @param array<string, mixed> $input */
    private static function record(array $input): DnsRecord
    {
        return DnsRecord::parse($input, self::ZONE);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function errors(array $input): array
    {
        try {
            self::record($input);
        } catch (DnsRecordInvalid $e) {
            return $e->errors;
        }
        self::fail('accepted ' . json_encode($input));
    }

    public function testNamesAreKeptRelativeToTheZone(): void
    {
        self::assertSame('@', self::record(['type' => 'A', 'value' => '192.0.2.1'])->name);
        self::assertSame('@', self::record(['name' => '@', 'type' => 'a', 'value' => '192.0.2.1'])->name);
        self::assertSame('@', self::record(['name' => 'Example.COM.', 'type' => 'A', 'value' => '192.0.2.1'])->name);
        self::assertSame('www', self::record(['name' => 'WWW', 'type' => 'A', 'value' => '192.0.2.1'])->name);
        self::assertSame('www', self::record(['name' => 'www.example.com', 'type' => 'A', 'value' => '192.0.2.1'])->name);
        self::assertSame('*.dev', self::record(['name' => '*.dev', 'type' => 'A', 'value' => '192.0.2.1'])->name);
        self::assertSame('_dmarc', self::record(['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=none'])->name);
        self::assertSame('www.example.com', self::record(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'])->fqdn(self::ZONE));
    }

    public function testBadNamesAreRefused(): void
    {
        self::assertSame(DnsRecordInvalid::OUTSIDE_ZONE, self::errors(['name' => 'www.other.com.', 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'a..b', 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'www.*', 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => '-www', 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => str_repeat('a', 64), 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => ['www'], 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        // 4 labels of 63 is 255 with the dots, over the 253 limit once the zone is added.
        $long = implode('.', array_fill(0, 4, str_repeat('a', 60)));
        self::assertSame(DnsRecordInvalid::TOO_LONG, self::errors(['name' => $long, 'type' => 'A', 'value' => '192.0.2.1'])['name'] ?? null);
        // Exactly 253 with the zone is allowed.
        $fits = implode('.', [str_repeat('a', 60), str_repeat('b', 60), str_repeat('c', 60), str_repeat('d', 58)]);
        self::assertSame(253, strlen(self::record(['name' => $fits, 'type' => 'A', 'value' => '192.0.2.1'])->fqdn(self::ZONE)));
    }

    public function testTypeTtlAndExtraFields(): void
    {
        self::assertSame(DnsRecordInvalid::REQUIRED, self::errors(['value' => '192.0.2.1'])['type'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'NS', 'value' => 'ns1.host.net'])['type'] ?? null, 'D-4: name servers only through the name server flow');
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'PTR', 'value' => 'x'])['type'] ?? null);
        self::assertSame(DnsRecord::DEFAULT_TTL, self::record(['type' => 'A', 'value' => '192.0.2.1'])->ttl);
        self::assertSame(300, self::record(['type' => 'A', 'value' => '192.0.2.1', 'ttl' => 300])->ttl);
        self::assertSame(DnsRecordInvalid::OUT_OF_RANGE, self::errors(['type' => 'A', 'value' => '192.0.2.1', 'ttl' => 299])['ttl'] ?? null);
        self::assertSame(DnsRecordInvalid::OUT_OF_RANGE, self::errors(['type' => 'A', 'value' => '192.0.2.1', 'ttl' => 86401])['ttl'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'A', 'value' => '192.0.2.1', 'ttl' => '3600'])['ttl'] ?? null);
        self::assertSame(DnsRecordInvalid::NOT_ALLOWED, self::errors(['type' => 'A', 'value' => '192.0.2.1', 'priority' => 10])['priority'] ?? null);
    }

    public function testAddresses(): void
    {
        self::assertSame('192.0.2.1', self::record(['type' => 'A', 'value' => '192.0.2.1'])->content);
        self::assertSame('2001:db8::1', self::record(['type' => 'AAAA', 'value' => '2001:DB8:0:0:0:0:0:1'])->content);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'A', 'value' => '2001:db8::1'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'A', 'value' => '192.0.2.256'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'AAAA', 'value' => '192.0.2.1'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::REQUIRED, self::errors(['type' => 'A'])['value'] ?? null);
    }

    public function testCnames(): void
    {
        $cname = self::record(['name' => 'shop', 'type' => 'CNAME', 'value' => 'Shops.Host.net.']);
        self::assertSame('shops.host.net', $cname->content);
        self::assertSame('shops.host.net.', $cname->providerContent());
        self::assertSame(DnsRecordInvalid::APEX, self::errors(['type' => 'CNAME', 'value' => 'shops.host.net'])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'shop', 'type' => 'CNAME', 'value' => '192.0.2.1'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'shop', 'type' => 'CNAME', 'value' => 'localhost'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'shop', 'type' => 'CNAME', 'value' => 'shop.example.com'])['value'] ?? null, 'not to itself');
    }

    public function testMailExchangers(): void
    {
        $mx = self::record(['type' => 'MX', 'value' => 'Mail.Host.net', 'priority' => 10]);
        self::assertSame('10 mail.host.net', $mx->content);
        self::assertSame('10 mail.host.net.', $mx->providerContent());
        self::assertSame(['name' => '@', 'type' => 'MX', 'ttl' => 3600, 'value' => 'mail.host.net', 'priority' => 10], $mx->fields());
        self::assertSame('0 .', self::record(['type' => 'MX', 'value' => '.', 'priority' => 0])->content, 'RFC 7505 null MX');
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'MX', 'value' => '.', 'priority' => 10])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::REQUIRED, self::errors(['type' => 'MX', 'value' => 'mail.host.net'])['priority'] ?? null);
        self::assertSame(DnsRecordInvalid::OUT_OF_RANGE, self::errors(['type' => 'MX', 'value' => 'mail.host.net', 'priority' => 65536])['priority'] ?? null);
    }

    public function testText(): void
    {
        $quote = self::record(['type' => 'TXT', 'value' => 'say "hi" \\ there ']);
        self::assertSame('say "hi" \\ there ', $quote->content, 'kept as typed, spaces included');
        self::assertSame('"say \\"hi\\" \\\\ there "', $quote->providerContent());
        $long = self::record(['type' => 'TXT', 'value' => str_repeat('k', 600)]);
        self::assertSame('"' . str_repeat('k', 255) . '" "' . str_repeat('k', 255) . '" "' . str_repeat('k', 90) . '"', $long->providerContent());
        self::assertSame(DnsRecordInvalid::TOO_LONG, self::errors(['type' => 'TXT', 'value' => str_repeat('k', 2049)])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'TXT', 'value' => "line\nbreak"])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'TXT', 'value' => 'caf' . "\u{e9}"])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::REQUIRED, self::errors(['type' => 'TXT', 'value' => ''])['value'] ?? null);
    }

    public function testServices(): void
    {
        $srv = self::record(['name' => '_sip._tcp', 'type' => 'SRV', 'value' => 'sip.host.net', 'priority' => 10, 'weight' => 5, 'port' => 5060]);
        self::assertSame('10 5 5060 sip.host.net', $srv->content);
        self::assertSame('10 5 5060 sip.host.net.', $srv->providerContent());
        self::assertSame(['name' => '_sip._tcp', 'type' => 'SRV', 'ttl' => 3600, 'value' => 'sip.host.net', 'priority' => 10, 'weight' => 5, 'port' => 5060], $srv->fields());
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['name' => 'sip', 'type' => 'SRV', 'value' => 'sip.host.net', 'priority' => 10, 'weight' => 5, 'port' => 5060])['name'] ?? null);
        self::assertSame(DnsRecordInvalid::REQUIRED, self::errors(['name' => '_sip._tcp', 'type' => 'SRV', 'value' => 'sip.host.net', 'priority' => 10, 'weight' => 5])['port'] ?? null);
    }

    public function testCertificateAuthorities(): void
    {
        $caa = self::record(['type' => 'CAA', 'tag' => 'issue', 'value' => 'letsencrypt.org']);
        self::assertSame('0 issue "letsencrypt.org"', $caa->content);
        self::assertSame(['name' => '@', 'type' => 'CAA', 'ttl' => 3600, 'value' => 'letsencrypt.org', 'flags' => 0, 'tag' => 'issue'], $caa->fields());
        self::assertSame('128 iodef "mailto:security@example.com"', self::record(['type' => 'CAA', 'flags' => 128, 'tag' => 'iodef', 'value' => 'mailto:security@example.com'])->content);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'CAA', 'flags' => 1, 'tag' => 'issue', 'value' => 'letsencrypt.org'])['flags'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'CAA', 'tag' => 'contactemail', 'value' => 'a@b.co'])['tag'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'CAA', 'tag' => 'issue', 'value' => 'ca"evil'])['value'] ?? null);
        self::assertSame(DnsRecordInvalid::INVALID, self::errors(['type' => 'CAA', 'tag' => 'iodef', 'value' => 'http://example.com'])['value'] ?? null);
    }

    public function testStoredRecordsRoundTrip(): void
    {
        foreach ([
            ['type' => 'A', 'value' => '192.0.2.1'],
            ['type' => 'MX', 'value' => 'mail.host.net', 'priority' => 5],
            ['name' => '_sip._udp', 'type' => 'SRV', 'value' => '.', 'priority' => 0, 'weight' => 0, 'port' => 0],
            ['type' => 'CAA', 'tag' => 'issuewild', 'value' => 'ca.example.net; account=12'],
            ['type' => 'TXT', 'value' => 'v=spf1 -all'],
        ] as $input) {
            $record = self::record($input);
            $stored = DnsRecord::stored($record->name, $record->type->value, $record->ttl, $record->content);
            self::assertTrue($stored->equals($record));
            self::assertTrue(self::record($stored->fields())->equals($record), (string) json_encode($input));
        }
    }

    public function testZoneRules(): void
    {
        $a = self::record(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1']);
        $sameAgain = self::record(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 600]);
        $second = self::record(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.2']);
        $cname = self::record(['name' => 'www', 'type' => 'CNAME', 'value' => 'host.net']);

        self::assertNull(DnsZoneRules::refusal([$a], $second));
        self::assertSame(DnsZoneRules::DUPLICATE, DnsZoneRules::refusal([$a], $sameAgain));
        self::assertSame(DnsZoneRules::CNAME_CONFLICT, DnsZoneRules::refusal([$a], $cname));
        self::assertSame(DnsZoneRules::CNAME_CONFLICT, DnsZoneRules::refusal([$cname], $a));
        self::assertSame(DnsZoneRules::CNAME_CONFLICT, DnsZoneRules::refusal([$cname], self::record(['name' => 'www', 'type' => 'CNAME', 'value' => 'other.net'])));
        self::assertNull(DnsZoneRules::refusal([$cname], self::record(['name' => 'api', 'type' => 'A', 'value' => '192.0.2.1'])));
        self::assertSame('cname', RecordType::CNAME->code());
    }
}
