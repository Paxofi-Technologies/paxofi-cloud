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

    public function testColoursAreNumbersOnlyAndNeverLeakIntoTheNextText(): void
    {
        $pdf = new PdfWriter();
        $pdf->box(0, 0, 10, 10, color: '#0B1F3A');
        $pdf->rule(0, 10, 20, color: '#FF6A13');
        $pdf->text(40, 60, 'White', 9, false, 'left', null, '#FFFFFF');
        $pdf->text(40, 80, 'Plain');

        self::assertSame(
            "0.04 0.12 0.23 rg 0 831.89 10 10 re f 0 g\n"
            . "1 0.42 0.07 RG 0.5 w 0 821.89 m 10 821.89 l S\n"
            . "1 1 1 rg\nBT /F1 9 Tf 40 781.89 Td (White) Tj ET\n0 g\n"
            . "BT /F1 9 Tf 40 761.89 Td (Plain) Tj ET\n",
            PdfInspector::streams($pdf->render())[0],
        );
    }

    public function testTheLogoIsDrawnAsShapesAndNeverAsAnImage(): void
    {
        $pdf = new PdfWriter();
        $pdf->logoMark(48, 40, 32);
        $pdf->text(40, 80, 'After');
        $bytes = $pdf->render();
        $stream = PdfInspector::streams($bytes)[0];

        self::assertTrue(PdfInspector::xrefIsValid($bytes));
        self::assertStringStartsWith("q 1.0000 0 0 -1.0000 48 801.89 cm\n", $stream);
        self::assertStringContainsString("Q\nBT /F1 9 Tf", $stream, 'the logo leaves the page state as it was');
        self::assertStringContainsString('/ShadingType 2', $bytes);
        foreach (['/XObject', '/Image', '/Pattern'] as $name) {
            self::assertStringNotContainsString($name, $bytes);
        }
    }

    public function testAnythingButAHexColourIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PdfWriter())->text(40, 60, 'x', color: "#FFFFFF rg /JS\n");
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

    public function testWrappedLinesFitAndLoseNothing(): void
    {
        $text = 'Web hosting: Business for ' . str_repeat('W', 60) . '.com (1 year)';
        $lines = PdfWriter::wrap($text, 100);

        self::assertGreaterThan(2, count($lines));
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(100.0, PdfWriter::width($line));
        }
        self::assertSame(str_replace(' ', '', $text), str_replace(' ', '', implode('', $lines)));
        self::assertSame(['Short text'], PdfWriter::wrap('Short text', 100));
        self::assertSame([''], PdfWriter::wrap('', 100));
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
        // Random base64 text barely compresses; about 2.9 MB of it across pages.
        for ($page = 0; $page < 80; ++$page) {
            $pdf->newPage();
            for ($line = 0; $line < 400; ++$line) {
                $pdf->text(40, 60, base64_encode(random_bytes(68)));
            }
        }

        $this->expectException(\LengthException::class);
        $pdf->render();
    }
}
