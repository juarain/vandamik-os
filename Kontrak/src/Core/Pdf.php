<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Core;

/**
 * Very small PDF writer (no Composer, no extension needed): A4 pages, the built-in Helvetica fonts,
 * lines, boxes and one kind of image (JPEG). Units are millimetres from the top left corner.
 */
final class Pdf
{
    public const W = 210.0;
    public const H = 297.0;
    private const K = 72 / 25.4;

    /** Character widths (1/1000 em) of Helvetica and Helvetica-Bold for the characters 32..126. */
    private const WIDTHS = [
        false => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
            1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
            333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584],
        true => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
            975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
            333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584],
    ];

    /** @var list<string> */
    private array $pages = [];
    /** @var array<string, array{data: string, w: int, h: int}> */
    private array $images = [];
    private int $page = -1;

    public function __construct(private readonly string $title)
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->page = count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Continues on an earlier page (0 = first), e.g. to add "Halaman 1 dari 3" at the end. */
    public function select(int $page): void
    {
        $this->page = max(0, min(count($this->pages) - 1, $page));
    }

    /** Text with its baseline at $y. $align: L (x = left), R (x = right edge), C (x = centre). */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $align = 'L', string $color = '#1c1917'): void
    {
        $t = self::encode($text);
        $w = self::rawWidth($t, $size, $bold);
        $x = match ($align) {
            'R' => $x - $w,
            'C' => $x - $w / 2,
            default => $x,
        };
        $this->pages[$this->page] .= sprintf(
            "BT /%s %.2F Tf %s rg %.2F %.2F Td (%s) Tj ET\n",
            $bold ? 'F2' : 'F1', $size, self::rgb($color), $x * self::K, (self::H - $y) * self::K, strtr($t, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)'])
        );
    }

    /** Wrapped text; returns the y of the line after the last one. */
    public function paragraph(float $x, float $y, float $width, string $text, float $size = 10, bool $bold = false, string $color = '#1c1917', float $leading = 1.35): float
    {
        foreach ($this->wrap($text, $width, $size, $bold) as $line) {
            $this->text($x, $y, $line, $size, $bold, 'L', $color);
            $y += $size * $leading / self::K;
        }

        return $y;
    }

    /** @return list<string> */
    public function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $part) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($part)) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->width($try, $size, $bold) > $width) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /** Text width in mm. */
    public function width(string $text, float $size, bool $bold = false): float
    {
        return self::rawWidth(self::encode($text), $size, $bold);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.2, string $color = '#d6d3d1'): void
    {
        $this->pages[$this->page] .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb($color), $width * self::K, $x1 * self::K, (self::H - $y1) * self::K, $x2 * self::K, (self::H - $y2) * self::K);
    }

    /** Box with its top left corner at x,y. */
    public function box(float $x, float $y, float $w, float $h, ?string $fill = null, ?string $stroke = null): void
    {
        $op = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->pages[$this->page] .= ($fill !== null ? self::rgb($fill) . " rg\n" : '') . ($stroke !== null ? self::rgb($stroke) . sprintf(" RG %.2F w\n", 0.2 * self::K) : '')
            . sprintf("%.2F %.2F %.2F %.2F re %s\n", $x * self::K, (self::H - $y - $h) * self::K, $w * self::K, $h * self::K, $op);
    }

    /** JPEG picture from memory; the same bytes are stored once. */
    public function jpeg(string $bytes, float $x, float $y, float $w, float $h): void
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
            return;
        }
        $name = 'I' . substr(md5($bytes), 0, 8);
        $this->images[$name] ??= ['data' => $bytes, 'w' => $info[0], 'h' => $info[1]];
        $this->pages[$this->page] .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $w * self::K, $h * self::K, $x * self::K, (self::H - $y - $h) * self::K, $name);
    }

    public function output(): string
    {
        $objects = [];
        $add = static function (string $body) use (&$objects): int {
            $objects[] = $body;

            return count($objects);
        };
        $zip = function_exists('gzcompress');
        $stream = static function (string $data, string $dict = '') use ($zip): string {
            if ($dict === '' && $zip) {
                $data = (string) gzcompress($data);
                $dict = '/Filter /FlateDecode ';
            }

            return '<< ' . $dict . '/Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
        };
        // 1 = catalog, 2 = page tree: filled in at the end, when the page numbers are known.
        $add('');
        $add('');
        $f1 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $f2 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $x = '';
        foreach ($this->images as $name => $img) {
            $id = $add($stream($img['data'], sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode ', $img['w'], $img['h'])));
            $x .= "/$name $id 0 R ";
        }
        $res = "<< /Font << /F1 $f1 0 R /F2 $f2 0 R >> /XObject << $x>> >>";
        $kids = [];
        foreach ($this->pages as $content) {
            $c = $add($stream($content));
            $kids[] = $add(sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>', self::W * self::K, self::H * self::K, $res, $c));
        }
        $info = $add('<< /Title (' . strtr(self::encode($this->title), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ') /Producer (Van Damik OS) /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>');
        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Count ' . count($kids) . ' /Kids [' . implode(' ', array_map(static fn (int $k): string => "$k 0 R", $kids)) . '] >>';

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R /Info $info 0 R >>\nstartxref\n$xref\n%%EOF";
    }

    private static function encode(string $text): string
    {
        $text = strtr($text, ['−' => '-', '×' => 'x', '→' => '->', "\t" => ' ', "\r" => '', "\n" => ' ']);
        if (function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        }

        return (string) (@iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text) ?: preg_replace('/[^\x20-\x7E]/', '?', $text));
    }

    private static function rawWidth(string $bytes, float $size, bool $bold): float
    {
        $sum = 0;
        foreach (str_split($bytes) as $c) {
            $sum += self::WIDTHS[$bold][ord($c) - 32] ?? 556;
        }

        return $bytes === '' ? 0.0 : $sum / 1000 * $size / self::K;
    }

    private static function rgb(string $hex): string
    {
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255);
    }
}
