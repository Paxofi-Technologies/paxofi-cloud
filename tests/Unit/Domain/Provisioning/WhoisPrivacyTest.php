<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Provisioning;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PHPUnit\Framework\TestCase;

/** WHOIS privacy rules (THREAT-MODEL-PROVISIONING.md PV-102, PV-104, PV-112). */
final class WhoisPrivacyTest extends TestCase
{
    public function testEveryNameUnderNgIsPrivateByTheRegistryAndNothingElse(): void
    {
        foreach (['ng', 'com.ng', 'org.ng', 'NG'] as $tld) {
            self::assertTrue(WhoisPrivacy::byRegistry($tld), $tld);
        }
        foreach (['com', 'ng.com', 'ngo', 'xng', ''] as $tld) {
            self::assertFalse(WhoisPrivacy::byRegistry($tld), $tld);
        }
    }

    public function testOnlyFreePrivacyIsOfferedAndStaffCanSwitchItOff(): void
    {
        self::assertTrue(WhoisPrivacy::offered('namecheap', true));
        self::assertFalse(WhoisPrivacy::offered('namecheap', false));
        self::assertFalse(WhoisPrivacy::offered('go54', true), 'go54 ID protection is paid (R-23)');
        self::assertSame(WhoisPrivacy::Private, WhoisPrivacy::ofStored(null), 'PV-102');
        self::assertSame(WhoisPrivacy::Public, WhoisPrivacy::ofStored('public'));
    }
}
