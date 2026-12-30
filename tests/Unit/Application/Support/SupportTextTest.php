<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Support;

use PaxofiCloud\Application\Support\SupportText;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-SUPPORT.md SU-2, SU-5 (SU-T10). */
final class SupportTextTest extends TestCase
{
    public function testPlainTextIsKeptAsItIs(): void
    {
        self::assertSame(["Hello,\n\n\t<b>é</b> https://example.test 😀", null], SupportText::message("  Hello,\r\n\r\n\t<b>é</b> https://example.test 😀 "));
        self::assertSame(['My invoice', null], SupportText::line(' My invoice '));
    }

    public function testWhatIsRefused(): void
    {
        self::assertSame([null, 'required'], SupportText::message(null));
        self::assertSame([null, 'required'], SupportText::message(" \n "));
        self::assertSame([null, 'invalid'], SupportText::message(['x']));
        self::assertSame([null, 'invalid'], SupportText::message("a\x00b"));
        self::assertSame([null, 'invalid'], SupportText::message("a\xFFb"));
        self::assertSame([null, 'invalid'], SupportText::message("a\u{202E}b"));
        self::assertSame([null, 'invalid'], SupportText::line("one\ntwo"));
        self::assertSame([null, 'invalid'], SupportText::line("one\u{2028}two"));
        self::assertSame([null, 'too_long'], SupportText::line(str_repeat('é', 151)));
        self::assertNull(SupportText::line(str_repeat('é', 150))[1]);
        self::assertSame([null, 'too_long'], SupportText::message(str_repeat('é', 5001)));
    }

    public function testACardNumberIsRefusedAndOtherNumbersAreNot(): void
    {
        // Built here so that no scanner takes a published test number for a real one.
        $card = '4' . str_repeat('1', 15);
        foreach ([$card, implode(' ', str_split($card, 4)), 'My card is ' . implode('-', str_split($card, 4)) . '.', '**' . implode('** _', str_split($card, 4)) . '_'] as $text) {
            self::assertSame([null, 'card_number'], SupportText::message($text));
        }
        self::assertSame([null, 'card_number'], SupportText::line($card));
        foreach (['4' . str_repeat('1', 14) . '2', '+234 803 000 0000', 'Bank session ' . str_repeat('4', 30), 'PXC-2026-000042', '1798621908000'] as $text) {
            self::assertNull(SupportText::message($text)[1], $text);
        }
    }
}
