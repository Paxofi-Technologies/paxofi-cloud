<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Documents;

/**
 * A small PDF 1.4 writer for invoices and credit notes (payments threat
 * model PD-3). It draws text in the two built-in fonts Helvetica and
 * Helvetica-Bold (WinAnsi), horizontal rules and filled boxes on A4 pages,
 * plus the PaxofiCloud logo mark as fixed shapes (never an image file), and
 * nothing else: no JavaScript, actions, links, forms, annotations,
 * images or embedded files, and it parses no input format. Every string is
 * converted to WinAnsi, stripped of control characters and escaped, so text
 * from a customer can never become PDF syntax. Output is deterministic.
 * Text, rules and boxes may have a colour, given as #RRGGBB.
 *
 * Coordinates are in points from the top-left corner of the page.
 */
final class PdfWriter
{
    public const float WIDTH = 595.28;
    public const float HEIGHT = 841.89;
    /** The most a document may be (PD-7). */
    public const int MAX_BYTES = 2_097_152;

    /** @var list<string> the content stream of each page */
    private array $pages = [];

    public function newPage(): void
    {
        $this->pages[] = '';
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /**
     * Writes one line of text with its baseline at $y. Text wider than
     * $maxWidth (when given) is cut and ends with "...".
     */
    public function text(float $x, float $y, string $text, float $size = 9.0, bool $bold = false, string $align = 'left', ?float $maxWidth = null, ?string $color = null): void
    {
        $text = self::winAnsi($text);
        if ($maxWidth !== null) {
            $text = self::fitBytes($text, $size, $bold, $maxWidth);
        }
        if ($text === '') {
            return;
        }
        $width = self::bytesWidth($text, $size, $bold);
        $left = match ($align) {
            'right' => $x - $width,
            'center' => $x - $width / 2,
            default => $x,
        };
        $line = sprintf('BT /%s %s Tf %s %s Td (%s) Tj ET', $bold ? 'F2' : 'F1', self::num($size), self::num($left), self::num(self::HEIGHT - $y), self::escape($text));
        $this->append($color === null ? $line . "\n" : self::rgb($color) . " rg\n" . $line . "\n0 g\n");
    }

    /** A horizontal rule from $x1 to $x2 at $y. */
    public function rule(float $x1, float $x2, float $y, float $thickness = 0.5, float $gray = 0.75, ?string $color = null): void
    {
        $this->append(sprintf("%s %s w %s %s m %s %s l S\n", $color === null ? self::num($gray) . ' G' : self::rgb($color) . ' RG', self::num($thickness), self::num($x1), self::num(self::HEIGHT - $y), self::num($x2), self::num(self::HEIGHT - $y)));
    }

    /** A filled box whose top-left corner is ($x, $y). */
    public function box(float $x, float $y, float $width, float $height, float $gray = 0.94, ?string $color = null): void
    {
        $this->append(sprintf("%s %s %s %s %s re f 0 g\n", $color === null ? self::num($gray) . ' g' : self::rgb($color) . ' rg', self::num($x), self::num(self::HEIGHT - $y - $height), self::num($width), self::num($height)));
    }

    /**
     * The PaxofiCloud logo mark, $size points square, its top-left corner at
     * ($x, $y): the same shapes and gradient as the website's logo
     * (frontend/src/components/Logo.tsx). Every operator is a constant, so
     * nothing but the position and size comes from outside.
     */
    public function logoMark(float $x, float $y, float $size): void
    {
        // The logo is drawn on a 32-point square with y going down, as in the SVG.
        $scale = $size / 32;
        $this->append(sprintf(
            "q %s 0 0 %s %s %s cm\n%s W n /S1 sh\n1 g %s f\nQ\n",
            sprintf('%.4F', $scale),
            sprintf('%.4F', -$scale),
            self::num($x),
            self::num(self::HEIGHT - $y),
            self::LOGO_SQUARE,
            self::LOGO_CLOUD,
        ));
    }

    /** A 32-point square with corners of radius 8. */
    private const string LOGO_SQUARE = '8 0 m 24 0 l 28.42 0 32 3.58 32 8 c 32 24 l 32 28.42 28.42 32 24 32 c 8 32 l 3.58 32 0 28.42 0 24 c 0 8 l 0 3.58 3.58 0 8 0 c h';
    private const string LOGO_CLOUD = '10 21.5 m 22.2 21.5 l 24.57 21.61 26.59 19.77 26.7 17.4 c 26.81 15.03 24.97 13.01 22.6 12.9 c '
        . '21.49 10.47 18.9 9.07 16.26 9.47 c 13.62 9.86 11.56 11.95 11.2 14.6 c 9.29 14.27 7.48 15.54 7.15 17.45 c 6.82 19.36 8.09 21.17 10 21.5 c h';
    /** The logo's gradient: brand blue #2F6BFF at the top left to brand teal #00BFA6 at the bottom right. */
    private const string LOGO_GRADIENT = '<< /ShadingType 2 /ColorSpace /DeviceRGB /Coords [0 0 32 32] /Extend [true true] '
        . '/Function << /FunctionType 2 /Domain [0 1] /C0 [0.184 0.42 1] /C1 [0 0.749 0.651] /N 1 >> >>';

    /** The width of $text in points, as it would be drawn. */
    public static function width(string $text, float $size = 9.0, bool $bold = false): float
    {
        return self::bytesWidth(self::winAnsi($text), $size, $bold);
    }

    /**
     * $text as lines no wider than $maxWidth, for text() to draw one by one. It
     * breaks at spaces, and inside a word only when the word alone is too wide.
     *
     * @return non-empty-list<string>
     */
    public static function wrap(string $text, float $maxWidth, float $size = 9.0, bool $bold = false): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $longer = $line === '' ? $word : $line . ' ' . $word;
            if (self::width($longer, $size, $bold) <= $maxWidth) {
                $line = $longer;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            foreach (mb_str_split($word) as $character) {
                if ($line !== '' && self::width($line . $character, $size, $bold) > $maxWidth) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $character;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    public function render(): string
    {
        if ($this->pages === []) {
            $this->newPage();
        }
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $next = 5;
        foreach ($this->pages as $content) {
            $stream = gzcompress($content, 9);
            if ($stream === false) {
                throw new \RuntimeException('The page could not be compressed.');
            }
            $pageId = $next;
            $contentId = $next + 1;
            $next += 2;
            $kids[] = $pageId . ' 0 R';
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /Shading << /S1 %s >> >> /Contents %d 0 R >>',
                self::num(self::WIDTH),
                self::num(self::HEIGHT),
                self::LOGO_GRADIENT,
                $contentId,
            );
            $objects[$contentId] = sprintf("<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream", strlen($stream), $stream);
        }
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), count($kids));
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($next) . "\n0000000000 65535 f \n";
        for ($id = 1; $id < $next; ++$id) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", $next, $xref);
        if (strlen($pdf) > self::MAX_BYTES) {
            throw new \LengthException('The document is too large.');
        }

        return $pdf;
    }

    private function append(string $operators): void
    {
        if ($this->pages === []) {
            $this->newPage();
        }
        $page = array_pop($this->pages) ?? '';
        $this->pages[] = $page . $operators;
    }

    /**
     * UTF-8 to WinAnsi (Windows-1252) bytes: control characters removed,
     * combining accents dropped, common Nigerian letters outside WinAnsi
     * mapped to their base letter, anything else that does not fit to "?".
     */
    public static function winAnsi(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', $text);
        $text = (string) preg_replace('/\p{Mn}+/u', '', $text);
        $text = strtr($text, self::BASE_LETTERS);
        $previous = mb_substitute_character();
        mb_substitute_character(0x3F);
        try {
            $bytes = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }

        return $bytes;
    }

    /** Letters used in Yoruba, Igbo and Hausa names that WinAnsi lacks. */
    private const array BASE_LETTERS = [
        'ẹ' => 'e', 'Ẹ' => 'E', 'ọ' => 'o', 'Ọ' => 'O', 'ṣ' => 's', 'Ṣ' => 'S', 'ń' => 'n', 'Ń' => 'N', 'ǹ' => 'n', 'Ǹ' => 'N',
        'ḿ' => 'm', 'Ḿ' => 'M', 'ṅ' => 'n', 'Ṅ' => 'N', 'ị' => 'i', 'Ị' => 'I', 'ụ' => 'u', 'Ụ' => 'U', 'ɓ' => 'b', 'Ɓ' => 'B',
        'ɗ' => 'd', 'Ɗ' => 'D', 'ƙ' => 'k', 'Ƙ' => 'K', 'ƴ' => 'y', 'Ƴ' => 'Y', 'ā' => 'a', 'Ā' => 'A', 'ē' => 'e', 'Ē' => 'E',
        'ī' => 'i', 'Ī' => 'I', 'ō' => 'o', 'Ō' => 'O', 'ū' => 'u', 'Ū' => 'U', '₦' => 'NGN ',
    ];

    private static function escape(string $bytes): string
    {
        return strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    private static function fitBytes(string $bytes, float $size, bool $bold, float $maxWidth): string
    {
        if (self::bytesWidth($bytes, $size, $bold) <= $maxWidth) {
            return $bytes;
        }
        $ellipsis = '...';
        $room = $maxWidth - self::bytesWidth($ellipsis, $size, $bold);
        $out = '';
        foreach (str_split($bytes) as $byte) {
            if (self::bytesWidth($out . $byte, $size, $bold) > $room) {
                break;
            }
            $out .= $byte;
        }

        return rtrim($out) . $ellipsis;
    }

    private static function bytesWidth(string $bytes, float $size, bool $bold): float
    {
        $table = $bold ? self::BOLD : self::REGULAR;
        $units = 0;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; ++$i) {
            $code = ord($bytes[$i]);
            $units += $code >= 32 && $code <= 126 ? $table[$code - 32] : 556;
        }

        return $units * $size / 1000;
    }

    /** "#0B1F3A" to the three numbers a PDF colour operator takes; nothing but digits, dots and spaces can come out. */
    private static function rgb(string $color): string
    {
        if (preg_match('/^#[0-9A-Fa-f]{6}$/D', $color) !== 1) {
            throw new \InvalidArgumentException('A colour is written #RRGGBB.');
        }

        return implode(' ', array_map(static fn (string $pair): string => self::num(hexdec($pair) / 255), str_split(substr($color, 1), 2)));
    }

    private static function num(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /** Helvetica glyph widths for ASCII 32 to 126 (Adobe font metrics). */
    private const array REGULAR = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** Helvetica-Bold glyph widths for ASCII 32 to 126 (Adobe font metrics). */
    private const array BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];
}
