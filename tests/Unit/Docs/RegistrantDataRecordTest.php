<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Docs;

use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-PROVISIONING PV-358 / PV-T163: a registrar the platform can
 * register with must be in the lawful-basis record and in the list the Privacy
 * Policy and the customer notices are written from, so registrant data never
 * goes to a registrar customers were not told about.
 */
final class RegistrantDataRecordTest extends TestCase
{
    public function testEveryRegistrarWeRegisterWithIsRecordedAndNamedToCustomers(): void
    {
        $root = dirname(__DIR__, 3);
        $record = (string) file_get_contents($root . '/docs/engineering/REGISTRANT-DATA-TRANSFERS.md');
        $list = (string) file_get_contents($root . '/frontend/src/lib/registrars.ts');
        self::assertNotSame('', $record);
        self::assertNotSame('', $list);

        foreach (RegistrarChoice::REGISTERS as $registrar) {
            self::assertMatchesRegularExpression('/^\| ' . preg_quote($registrar, '/') . ' \|/m', $record, $registrar . ' is missing from the registrars table of REGISTRANT-DATA-TRANSFERS.md');
            self::assertStringContainsString("id: '" . $registrar . "'", $list, $registrar . ' is missing from frontend/src/lib/registrars.ts');
        }
        preg_match_all("/id: '([a-z0-9]+)'/", $list, $ids);
        self::assertSame([], array_values(array_diff($ids[1], RegistrarChoice::REGISTERS)), 'the customer list names a registrar the platform does not use');
    }
}
