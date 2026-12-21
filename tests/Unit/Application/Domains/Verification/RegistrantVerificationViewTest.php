<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Verification;

use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationView;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-331: what My domains is given about the registrant's email. */
final class RegistrantVerificationViewTest extends TestCase
{
    public function testOnlyTheThreeKnownStatesAreShownAndTheDateOnlyWhileItMatters(): void
    {
        $by = new \DateTimeImmutable('2027-01-05T10:00:00Z');

        self::assertSame(['state' => 'confirmed', 'confirm_by' => null], RegistrantVerificationView::of('confirmed', $by)?->toArray());
        self::assertSame(['state' => 'waiting', 'confirm_by' => '2027-01-05T10:00:00+00:00'], RegistrantVerificationView::of('waiting', $by)?->toArray());
        self::assertSame(['state' => 'not_confirmed', 'confirm_by' => '2027-01-05T10:00:00+00:00'], RegistrantVerificationView::of('not_confirmed', $by)?->toArray());
        self::assertNull(RegistrantVerificationView::of('suspended', $by));
        self::assertNull(RegistrantVerificationView::of(null, $by));
    }
}
