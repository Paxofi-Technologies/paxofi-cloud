<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Docs;

use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Provisioning\Registration\NameServers;
use PHPUnit\Framework\TestCase;

/** PV-395: the deployments and the customer portal name exactly the servers the code calls ours; one typing mistake would send new domains nowhere. */
final class OurNameServersSettingTest extends TestCase
{
    public function testEveryPlaceNamesTheSameServers(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['production', 'staging'] as $deployment) {
            $compose = (string) file_get_contents($root . '/deploy/' . $deployment . '/compose.yaml');
            self::assertSame(1, preg_match_all('/^\s+DOMAIN_DEFAULT_NAMESERVERS: (\S+)$/m', $compose, $found), $deployment);
            self::assertSame(OurNameServers::HOSTS, NameServers::fromSetting($found[1][0]), $deployment);
        }
        $portal = (string) file_get_contents($root . '/frontend/src/lib/nameServers.ts');
        self::assertStringContainsString("OUR_HOSTS: readonly string[] = ['" . implode("', '", OurNameServers::HOSTS) . "'];", $portal);
    }
}
