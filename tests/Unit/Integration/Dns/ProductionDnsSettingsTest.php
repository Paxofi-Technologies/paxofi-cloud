<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Dns;

use PaxofiCloud\Integration\Dns\NameServerAddresses;
use PaxofiCloud\Integration\Dns\PowerDns\PowerDnsZones;
use PHPUnit\Framework\TestCase;

/** The production container set connects the provider worker, and nothing else, to our DNS servers (ADR-003, DM-17). */
final class ProductionDnsSettingsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    public function testOnlyTheProviderWorkerHasTheSettingsAndTheyAreAccepted(): void
    {
        $compose = (string) file_get_contents(self::ROOT . 'deploy/production/compose.yaml');
        $settings = ['POWERDNS_API_URL' => '', 'POWERDNS_API_CA_FILE' => '', 'DNS_SERVER_ADDRESSES' => ''];
        self::assertSame(1, preg_match('/^  provider-worker:\n(?:(?:    .*)?\n)+/m', $compose, $worker));
        foreach (array_keys($settings) as $name) {
            self::assertSame(1, preg_match_all('/^ +' . $name . ': (\S+)$/m', $compose), $name);
            self::assertSame(1, preg_match('/^      ' . $name . ': (\S+)$/m', $worker[0] ?? '', $found), $name);
            $settings[$name] = $found[1] ?? '';
        }

        $endpoint = PowerDnsZones::endpoint($settings['POWERDNS_API_URL'], $settings['POWERDNS_API_CA_FILE']);
        self::assertSame($settings['POWERDNS_API_CA_FILE'], $endpoint->caFile);
        self::assertCount(3, NameServerAddresses::fromSetting($settings['DNS_SERVER_ADDRESSES']));
    }

    public function testTheImageHoldsTheAuthorityTheSettingNames(): void
    {
        $file = 'deploy/production/dns-api-ca.pem';
        self::assertStringContainsString('POWERDNS_API_CA_FILE: /app/' . $file . "\n", (string) file_get_contents(self::ROOT . 'deploy/production/compose.yaml'));
        self::assertStringContainsString("COPY --chown=root:root {$file} {$file}\n", (string) file_get_contents(self::ROOT . 'docker/production/php.Dockerfile'));

        $pem = (string) file_get_contents(self::ROOT . $file);
        self::assertStringNotContainsString('PRIVATE KEY', $pem);
        $certificate = openssl_x509_parse($pem);
        self::assertIsArray($certificate);
        self::assertSame(['CN' => 'PaxofiCloud DNS API CA'], $certificate['subject'] ?? null);
        $extensions = $certificate['extensions'] ?? null;
        self::assertIsArray($extensions);
        self::assertSame('CA:TRUE', $extensions['basicConstraints'] ?? null);
        self::assertSame(1, openssl_x509_verify($pem, $pem));
        self::assertGreaterThan(strtotime('+1 year'), $certificate['validTo_time_t'] ?? 0);
    }
}
