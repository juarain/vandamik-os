<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

/** Indonesian formatting for the contract text. */
final class Text
{
    private const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    private const DAYS = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    private const ROMAN = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    public static function rupiah(int $n): string
    {
        return 'Rp' . number_format($n, 0, ',', '.');
    }

    public static function date(?string $ymd, bool $day = false): ?string
    {
        if ($ymd === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) !== 1) {
            return null;
        }
        $t = (int) $m[3] . ' ' . self::MONTHS[(int) $m[2] - 1] . ' ' . $m[1];

        return $day ? self::DAYS[(int) gmdate('w', (int) strtotime(substr($ymd, 0, 10) . ' UTC'))] . ', ' . $t : $t;
    }

    public static function clock(?string $hms): ?string
    {
        return $hms === null || $hms === '' ? null : str_replace(':', '.', substr($hms, 0, 5));
    }

    public static function roman(int $month): string
    {
        return self::ROMAN[$month - 1] ?? (string) $month;
    }

    /** 1500000 → "satu juta lima ratus ribu" */
    public static function words(int $n): string
    {
        $w = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
        $f = static function (int $n) use (&$f, $w): string {
            return trim(match (true) {
                $n < 12 => $w[$n],
                $n < 20 => $w[$n - 10] . ' belas',
                $n < 100 => $w[intdiv($n, 10)] . ' puluh ' . $f($n % 10),
                $n < 200 => 'seratus ' . $f($n - 100),
                $n < 1000 => $w[intdiv($n, 100)] . ' ratus ' . $f($n % 100),
                $n < 2000 => 'seribu ' . $f($n - 1000),
                $n < 1000000 => $f(intdiv($n, 1000)) . ' ribu ' . $f($n % 1000),
                $n < 1000000000 => $f(intdiv($n, 1000000)) . ' juta ' . $f($n % 1000000),
                default => $f(intdiv($n, 1000000000)) . ' miliar ' . $f($n % 1000000000),
            });
        };

        return $n === 0 ? 'nol' : (string) preg_replace('/\s+/', ' ', $f($n));
    }

    public static function slug(string $text, int $max = 60): string
    {
        $t = (string) (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text);
        $t = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace(["'", '`', '"'], '', $t))), '-');

        return rtrim(substr($t, 0, $max), '-');
    }

    /** Last day of a contract of $months that starts on $start: 1 Jan + 6 months → 30 Jun. */
    public static function endDate(string $start, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $start));
        $m += $months;
        $y += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $last = (int) gmdate('t', (int) gmmktime(0, 0, 0, $m, 1, $y));

        return $d > $last ? sprintf('%04d-%02d-%02d', $y, $m, $last) : gmdate('Y-m-d', (int) gmmktime(0, 0, 0, $m, $d - 1, $y));
    }

    public static function age(string $birth, string $today): int
    {
        return (int) (new \DateTimeImmutable($birth))->diff(new \DateTimeImmutable($today))->format('%r%y');
    }
}
