<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsRecordInvalid;
use PaxofiCloud\Domain\Dns\EmailSetup;
use PaxofiCloud\Domain\Dns\SpfRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What each email service needs, and which typed values are taken (THREAT-MODEL-PROVISIONING.md PV-367, PV-370; PV-T-DNS6, PV-T-DNS10). */
final class EmailSetupTest extends TestCase
{
    private const string MICROSOFT = 'example-com.mail.protection.outlook.com';

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function errors(array $input): array
    {
        try {
            EmailSetup::parse($input, 'example.com');
        } catch (DnsRecordInvalid $e) {
            return $e->errors;
        }

        return [];
    }

    /**
     * @param list<DnsRecord> $records
     * @return list<string>
     */
    private static function lines(array $records): array
    {
        return array_map(static fn (DnsRecord $r): string => $r->name . ' ' . $r->type->value . ' ' . $r->content, $records);
    }

    public function testGoogle(): void
    {
        $key = 'v=DKIM1; k=rsa; p=' . str_repeat('A', 392);
        $setup = EmailSetup::parse([
            'provider' => 'google',
            'verification' => 'google-site-verification=' . str_repeat('a', 43),
            'dkim_value' => '"' . substr($key, 0, 255) . '" "' . substr($key, 255) . '"',
        ], 'example.com');

        self::assertSame(['@ MX 1 smtp.google.com'], self::lines($setup->mail));
        self::assertSame(['_spf.google.com', '~all'], [$setup->sender, $setup->closing]);
        self::assertSame(['google._domainkey TXT ' . $key], self::lines($setup->owned));
        self::assertSame('google-site-verification=' . str_repeat('a', 43), $setup->verification?->content);
    }

    public function testMicrosoft(): void
    {
        $setup = EmailSetup::parse([
            'provider' => 'microsoft',
            'mail_host' => 'Example-com.mail.protection.outlook.com.',
            'dkim_target_1' => 'selector1-example-com._domainkey.contoso.onmicrosoft.com',
            'dkim_target_2' => 'selector2-example-com._domainkey.contoso.n-v1.dkim.mail.microsoft',
        ], 'example.com');

        self::assertSame(['@ MX 0 ' . self::MICROSOFT], self::lines($setup->mail));
        self::assertSame([
            'autodiscover CNAME autodiscover.outlook.com',
            'selector1._domainkey CNAME selector1-example-com._domainkey.contoso.onmicrosoft.com',
            'selector2._domainkey CNAME selector2-example-com._domainkey.contoso.n-v1.dkim.mail.microsoft',
        ], self::lines($setup->owned));
        self::assertSame([], self::errors(['provider' => 'microsoft', 'mail_host' => 'example-com.o-v1.mx.microsoft']));
    }

    public function testZoho(): void
    {
        $setup = EmailSetup::parse(['provider' => 'zoho', 'region' => 'eu', 'spf' => 'v=spf1 include:zohomail.eu ~all', 'dkim_selector' => 'zmail._domainkey.example.com', 'dkim_value' => 'v=DKIM1; k=rsa; p=' . str_repeat('B', 216)], 'example.com');

        self::assertSame(['@ MX 10 mx.zoho.eu', '@ MX 20 mx2.zoho.eu', '@ MX 50 mx3.zoho.eu'], self::lines($setup->mail));
        self::assertSame('zohomail.eu', $setup->sender);
        self::assertSame('zmail._domainkey', $setup->owned[0]->name);
        self::assertSame([], self::errors(['provider' => 'zoho', 'region' => 'com', 'spf' => 'one.zoho.com']));
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    #[DataProvider('refused')]
    public function testOnlyTheProvidersOwnValuesAreTaken(array $input, array $errors): void
    {
        self::assertSame($errors, self::errors($input));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function refused(): iterable
    {
        $m = ['provider' => 'microsoft'];
        $z = ['provider' => 'zoho', 'region' => 'com'];
        yield 'no provider' => [[], ['provider' => 'required']];
        yield 'unknown provider' => [['provider' => 'other'], ['provider' => 'invalid']];
        yield 'no mail server' => [$m, ['mail_host' => 'required']];
        yield 'look-alike mail server' => [$m + ['mail_host' => 'x.mail.protection.outlook.com.evil.example'], ['mail_host' => 'invalid']];
        yield 'look-alike ending' => [$m + ['mail_host' => 'xmail.protection.outlook.com'], ['mail_host' => 'invalid']];
        yield 'one signing name' => [$m + ['mail_host' => self::MICROSOFT, 'dkim_target_1' => 'selector1-example-com._domainkey.contoso.onmicrosoft.com'], ['dkim_target_2' => 'required']];
        yield 'signing names swapped' => [
            $m + ['mail_host' => self::MICROSOFT, 'dkim_target_1' => 'selector2-example-com._domainkey.contoso.onmicrosoft.com', 'dkim_target_2' => 'selector2-example-com._domainkey.contoso.onmicrosoft.com.evil.example'],
            ['dkim_target_1' => 'invalid', 'dkim_target_2' => 'invalid'],
        ];
        yield 'another provider\'s code' => [['provider' => 'google', 'verification' => 'MS=ms12345678'], ['verification' => 'invalid']];
        yield 'another provider\'s field' => [['provider' => 'google', 'mail_host' => self::MICROSOFT], ['mail_host' => 'not_allowed']];
        yield 'not a key' => [['provider' => 'google', 'dkim_value' => 'v=spf1 ~all'], ['dkim_value' => 'invalid']];
        yield 'selector without key' => [['provider' => 'google', 'dkim_selector' => 'google'], ['dkim_value' => 'required']];
        yield 'zoho key needs its selector' => [$z + ['spf' => 'zoho.com', 'dkim_value' => 'v=DKIM1; k=rsa; p=' . str_repeat('B', 216)], ['dkim_selector' => 'required']];
        yield 'zoho rule of another region' => [$z + ['spf' => 'v=spf1 include:zohomail.eu ~all'], ['spf' => 'invalid']];
        yield 'zoho rule that lets others send' => [$z + ['spf' => 'v=spf1 include:zohomail.com include:evil.example ~all'], ['spf' => 'invalid']];
        yield 'zoho rule open to all' => [$z + ['spf' => 'v=spf1 include:zohomail.com +all'], ['spf' => 'invalid']];
        yield 'zoho region' => [['provider' => 'zoho', 'region' => 'xx', 'spf' => 'zoho.com'], ['region' => 'invalid']];
        yield 'not text' => [$m + ['mail_host' => ['x']], ['mail_host' => 'invalid']];
        yield 'too long' => [['provider' => 'google', 'dkim_value' => str_repeat('a', 2049)], ['dkim_value' => 'too_long']];
    }

    public function testTheSenderJoinsTheExistingRule(): void
    {
        self::assertSame(['v=spf1 a ip4:8.8.8.8 -all', 'v=spf1 +ip4:8.8.8.8/32 ~all', 'v=spf1 ip4:8.8.8.80 ip4:8.8.8.8 ~all'], [
            SpfRule::allowingAddress('v=spf1 a -all', '8.8.8.8'),
            SpfRule::allowingAddress('v=spf1 +ip4:8.8.8.8/32 ~all', '8.8.8.8'),
            SpfRule::allowingAddress('v=spf1 ip4:8.8.8.80 ~all', '8.8.8.8'),
        ]);
        self::assertSame('v=spf1 a include:_spf.google.com -all', SpfRule::allowing('v=spf1 a -all', '_spf.google.com'));
        self::assertSame('v=spf1 include:_spf.google.com redirect=x.example', SpfRule::allowing('v=spf1 redirect=x.example', '_spf.google.com'));
        self::assertSame('v=spf1 mx include:_spf.google.com', SpfRule::allowing('v=spf1 mx', '_spf.google.com'));
        self::assertSame('v=spf1  INCLUDE:_spf.Google.com ~all', SpfRule::allowing('v=spf1  INCLUDE:_spf.Google.com ~all', '_spf.google.com'), 'already there');
        self::assertSame('v=spf1 -include:zoho.com include:zoho.com ~all', SpfRule::allowing('v=spf1 -include:zoho.com ~all', 'zoho.com'), 'a refusal is not a permission');
        self::assertSame(6, SpfRule::lookups('v=spf1 a mx/24 a:x.example ip4:192.0.2.1 include:y.example ?exists:z.example redirect=q.example'));
    }
}
