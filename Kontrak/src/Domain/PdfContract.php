<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\Pdf;
use VanDamik\Kontrak\Core\Upload;

/** Prints a Document as a formal A4 contract. */
final class PdfContract
{
    private const L = 22.0;
    private const R = 188.0;
    private const BOTTOM = 272.0;
    private const INK = '#1f2328';
    private const SOFT = '#565c66';
    private const BRAND = '#c22c02';

    private Pdf $pdf;
    private float $y = 0;

    /**
     * @param array<string, mixed> $doc Document::build
     * @param string $logo picture bytes
     * @param array{company: string, employee: string, proof: list<string>}|null $signed signature pictures; null = draft
     */
    public static function render(array $doc, string $logo, ?array $signed): string
    {
        return (new self())->run($doc, $logo, $signed);
    }

    private function run(array $doc, string $logo, ?array $signed): string
    {
        $this->pdf = $p = new Pdf($doc['title'] . ' ' . ($signed !== null ? $doc['number'] : 'DRAF'));
        $img = Upload::flatten($logo);
        $k = min(24 / $img['h'], 60 / $img['w']);
        $p->jpeg($img['bytes'], Pdf::W / 2 - $img['w'] * $k / 2, 13, $img['w'] * $k, $img['h'] * $k);
        $this->y = 13 + $img['h'] * $k + 9;
        foreach ($p->wrap(mb_strtoupper($doc['title']), 160, 15, true) as $line) {
            $p->text(Pdf::W / 2, $this->y, $line, 15, true, 'C', self::INK);
            $this->y += 7;
        }
        $p->text(Pdf::W / 2, $this->y - 0.8, 'Nomor: ' . $doc['number'], 10, false, 'C', self::SOFT);
        $this->y += 4;
        $p->line(self::L, $this->y, self::R, $this->y, 0.6, self::BRAND);
        $this->y += 8;

        foreach ($doc['parties'] as $party) {
            $this->rows($party['label'], $party['rows']);
        }
        $this->rows('Ringkasan Pekerjaan', $doc['summary']);
        $this->blocks($doc['intro']);
        $this->y += 3;
        foreach ($doc['sections'] as $s) {
            $this->room(20);
            $p->text(Pdf::W / 2, $this->y, 'Pasal ' . $s['no'], 10.5, true, 'C', self::INK);
            $this->y += 5;
            foreach ($p->wrap($s['heading'], 150, 10.5, true) as $line) {
                $p->text(Pdf::W / 2, $this->y, $line, 10.5, true, 'C', self::INK);
                $this->y += 5;
            }
            $this->y += 1.5;
            $this->blocks($s['blocks']);
            $this->y += 3.5;
        }
        $this->blocks($doc['closing']);
        $this->signatures($doc, $signed);
        $this->frame($doc, $signed !== null);

        return $p->output();
    }

    /** @param list<array{0: string, 1: string}> $rows */
    private function rows(string $label, array $rows): void
    {
        $this->room(20);
        $this->pdf->text(self::L, $this->y, $label, 10.5, true, 'L', self::BRAND);
        $this->y += 5.8;
        foreach ($rows as [$k, $v]) {
            $lines = $this->pdf->wrap($v, self::R - self::L - 46, 10);
            $this->room(count($lines) * 4.9);
            $this->pdf->text(self::L, $this->y, $k, 10, false, 'L', self::SOFT);
            $this->pdf->text(self::L + 42, $this->y, ':', 10, false, 'L', self::SOFT);
            foreach ($lines as $line) {
                $this->pdf->text(self::L + 46, $this->y, $line, 10, false, 'L', self::INK);
                $this->y += 4.9;
            }
            $this->y += 0.5;
        }
        $this->y += 4;
    }

    /** @param list<array{m: ?string, x: string}> $blocks */
    private function blocks(array $blocks): void
    {
        foreach ($blocks as $b) {
            $in = $b['m'] !== null ? 7.0 : 0.0;
            foreach ($this->pdf->wrap($b['x'], self::R - self::L - $in, 10) as $i => $line) {
                $this->room(5);
                if ($i === 0 && $b['m'] !== null) {
                    $this->pdf->text(self::L, $this->y, $b['m'], 10, false, 'L', self::INK);
                }
                $this->pdf->text(self::L + $in, $this->y, $line, 10, false, 'L', self::INK);
                $this->y += 5;
            }
            $this->y += 0.8;
        }
    }

    private function signatures(array $doc, ?array $signed): void
    {
        $p = $this->pdf;
        $proof = $signed['proof'] ?? [];
        $this->room(70 + count($proof) * 4);
        $this->y += 6;
        $p->text(self::L, $this->y, $doc['place_date'], 10, false, 'L', self::INK);
        $this->y += 8;
        $top = $this->y;
        foreach (['company' => 62.0, 'employee' => 148.0] as $who => $x) {
            $s = $doc['sign'][$who];
            $y = $top;
            $p->text($x, $y, $who === 'company' ? 'Pihak Pertama' : 'Pihak Kedua', 10, true, 'C', self::INK);
            foreach (array_slice($p->wrap($s['org'], 74, 9.5), 0, 2) as $line) {
                $y += 4.6;
                $p->text($x, $y, $line, 9.5, false, 'C', self::SOFT);
            }
            $box = $top + 11;
            if ($signed !== null) {
                $img = Upload::flatten($signed[$who]);
                $k = min(24 / $img['h'], 56 / $img['w']);
                $p->jpeg($img['bytes'], $x - $img['w'] * $k / 2, $box + (24 - $img['h'] * $k) / 2, $img['w'] * $k, $img['h'] * $k);
            } else {
                $p->text($x, $box + 13, '(belum ditandatangani)', 9, false, 'C', '#a8a29e');
            }
            $y = $box + 30;
            foreach ($p->wrap($s['name'], 76, 10, true) as $line) {
                $p->text($x, $y, $line, 10, true, 'C', self::INK);
                $y += 4.8;
            }
            $p->line($x - 34, $y - 3.4, $x + 34, $y - 3.4, 0.2, '#a8a29e');
            foreach ($p->wrap($s['role'], 76, 9.5) as $line) {
                $p->text($x, $y + 1, $line, 9.5, false, 'C', self::SOFT);
                $y += 4.6;
            }
            $this->y = max($this->y, $y);
        }
        $this->y += 7;
        foreach ($proof as $text) {
            foreach ($p->wrap($text, self::R - self::L, 8) as $line) {
                $this->room(4);
                $p->text(self::L, $this->y, $line, 8, false, 'L', self::SOFT);
                $this->y += 3.8;
            }
        }
    }

    private function frame(array $doc, bool $final): void
    {
        $n = $this->pdf->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $this->pdf->select($i);
            $this->pdf->line(self::L, 281, self::R, 281);
            $this->pdf->text(self::L, 286, $final ? $doc['title'] . ' · ' . $doc['number'] : 'DRAF, belum berlaku sebagai kontrak', 8, !$final, 'L', $final ? self::SOFT : self::BRAND);
            $this->pdf->text(self::R, 286, 'Halaman ' . ($i + 1) . ' dari ' . $n, 8, false, 'R', self::SOFT);
        }
    }

    private function room(float $need): void
    {
        if ($this->y + $need > self::BOTTOM) {
            $this->pdf->addPage();
            $this->y = 24;
        }
    }
}
