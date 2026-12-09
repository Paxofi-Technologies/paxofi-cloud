<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

/** Reads back the PDFs the PdfWriter makes: the page streams, inflated, and the xref table checked. */
final class PdfInspector
{
    /** @return list<string> each page's content stream */
    public static function streams(string $pdf): array
    {
        preg_match_all('/<< \/Length (\d+) \/Filter \/FlateDecode >>\nstream\n/', $pdf, $matches, PREG_OFFSET_CAPTURE);
        $streams = [];
        foreach ($matches[0] as $i => $match) {
            $start = $match[1] + strlen($match[0]);
            $inflated = gzuncompress(substr($pdf, $start, (int) $matches[1][$i][0]));
            if ($inflated === false) {
                throw new \RuntimeException('A stream did not inflate.');
            }
            $streams[] = $inflated;
        }

        return $streams;
    }

    /** All the text drawn with Tj, in order, unescaped and back in UTF-8. */
    public static function text(string $pdf): string
    {
        $lines = [];
        foreach (self::streams($pdf) as $stream) {
            preg_match_all('/\((?:[^\\\\()]|\\\\.)*\) Tj/s', $stream, $m);
            foreach ($m[0] as $tj) {
                $raw = substr($tj, 1, -4);
                $lines[] = mb_convert_encoding(preg_replace('/\\\\(.)/s', '$1', $raw) ?? '', 'UTF-8', 'Windows-1252');
            }
        }

        return implode("\n", $lines);
    }

    /** True when every xref entry points at the start of its object and startxref at the table. */
    public static function xrefIsValid(string $pdf): bool
    {
        if (preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m) !== 1) {
            return false;
        }
        $xref = (int) $m[1];
        if (!str_starts_with(substr($pdf, $xref), "xref\n0 ")) {
            return false;
        }
        preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $head);
        $count = (int) ($head[1] ?? 0);
        $table = substr($pdf, $xref + strlen($head[0] ?? ''));
        for ($id = 1; $id < $count; ++$id) {
            $offset = (int) substr($table, $id * 20, 10);
            if (!str_starts_with(substr($pdf, $offset), $id . " 0 obj\n")) {
                return false;
            }
        }

        return $count > 1;
    }
}
