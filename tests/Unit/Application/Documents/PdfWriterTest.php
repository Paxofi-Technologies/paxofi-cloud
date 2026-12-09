<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Documents;

use PaxofiCloud\Application\Documents\PdfWriter;
use PaxofiCloud\Tests\Support\PdfInspector;
use PHPUnit\Framework\TestCase;

/** The PDF writer (payments threat model PD-3, PT-55, PT-56). */
final class PdfWriterTest extends TestCase
{
    public function testItWritesAValidPdfWithACorrectXrefTable(): void
    {
        $pdf = new PdfWriter();
        $pdf->text(40, 60, 'Invoice PXC-2026-000001', 18, true);
        $pdf->rule(40, 555, 70);
        $pdf->box(40, 80, 515, 20);
        $pdf->newPage();
        $pdf->text(40, 60, 'Page two');
        $bytes = $pdf->render();

        self::assertStringStartsWith('%PDF-1.4', $bytes);
        self::assertStringEndsWith("%%EOF\n", $bytes);
        self::assertTrue(PdfInspector::xrefIsValid($bytes));
        self::assertStringContainsString('/Count 2', $bytes);
        self::assertSame("Invoice PXC-2026-000001\nPage two", PdfInspector::text($bytes));
    }

    public function testCustomerTextCannotBecomePdfSyntax(): void
    {
        $pdf = new PdfWriter();
        $hostile = "Acme) Tj ET /JavaScript (app.alert(1)) /OpenAction << /S /JavaScript >> \\ (";
        $pdf->text(40, 60, $hostile);
        $pdf->text(40, 80, "Line\nbreak\r\x00null\u{202E}rtl\u{2028}sep");
        $bytes = $pdf->render();
        $stream = PdfInspector::streams($bytes)[0];

        // Exactly two lines, each one whole text operator with one string: the brackets and backslash were escaped.
        $lines = explode("\n", rtrim($stream, "\n"));
        self::assertCount(2, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^BT \/F1 9 Tf [0-9.]+ [0-9.]+ Td \((?:[^\\\\()]|\\\\.)*\) Tj ET$/s', $line);
        }
        self::assertStringContainsString('(Acme\) Tj ET /JavaScript \(app.alert\(1\)\) /OpenAction << /S /JavaScript >> \\\\ \() Tj', $stream);
        self::assertStringNotContainsString("\n" . 'break', $stream);
        self::assertSame(0, preg_match('/[\x00-\x09\x0B-\x1F]/', $stream), 'no control characters inside the stream text');
        self::assertSame($hostile . "\nLine break null rtl sep", PdfInspector::text($bytes));
        // The file itself never has an action, script, link, form or embedded file.
        foreach (['/JS', '/JavaScript', '/URI', '/Launch', '/AA', '/OpenAction', '/AcroForm', '/EmbeddedFile', '/Annots'] as $name) {
            self::assertStringNotContainsString($name, $bytes, $name . ' appears outside the compressed stream');
        }
    }

    public function testNigerianLettersAndTheNairaSignAreTransliterated(): void
    {
        // Accents WinAnsi has are kept; dots below and stacked tone marks are dropped.
        self::assertSame('Ádébáyo Ògúnlesí, Ìkejà', mb_convert_encoding(PdfWriter::winAnsi('Ádébáyọ̀ Ògúnlẹ́sí, Ìkẹjà'), 'UTF-8', 'Windows-1252'));
        self::assertSame('Sola Sanusi', mb_convert_encoding(PdfWriter::winAnsi('Ṣọla Ṣanusi'), 'UTF-8', 'Windows-1252'));
        self::assertSame('NGN 5,000', PdfWriter::winAnsi('₦5,000'));
        self::assertSame('Caf' . "\xE9", PdfWriter::winAnsi('Café'), 'a letter WinAnsi has is kept');
        self::assertSame('??', PdfWriter::winAnsi('中文'), 'anything else is a question mark');
    }

    public function testLongTextIsCutToItsWidth(): void
    {
        $pdf = new PdfWriter();
        $pdf->text(40, 60, str_repeat('W', 200), 9, false, 'left', 100);
        $text = PdfInspector::text($pdf->render());

        self::assertStringEndsWith('...', $text);
        self::assertLessThanOrEqual(100.0, PdfWriter::width($text));
    }

    public function testOutputIsDeterministic(): void
    {
        $make = static function (): string {
            $pdf = new PdfWriter();
            $pdf->text(40, 60, 'Same bytes', 12, true, 'right');

            return $pdf->render();
        };

        self::assertSame($make(), $make());
    }

    public function testADocumentOverTheSizeLimitIsRefused(): void
    {
        $pdf = new PdfWriter();
        // Random text does not compress; about 2.6 MB of it across pages.
        mt_srand(7);
        for ($page = 0; $page < 40; ++$page) {
            $pdf->newPage();
            for ($line = 0; $line < 700; ++$line) {
                $s = '';
                for ($i = 0; $i < 90; ++$i) {
                    $s .= chr(mt_rand(33, 126));
                }
                $pdf->text(40, 60, $s);
            }
        }

        $this->expectException(\LengthException::class);
        $pdf->render();
    }
}
