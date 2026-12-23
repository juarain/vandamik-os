<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Decimal;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Pdf;
use VanDamik\Karyawan\Core\Support;

/** One payslip on one A4 page, ready to print and file. Every number comes from the stored (final) slip. */
final class PayslipPdf
{
    private const BRAND = '#d63000';
    private const MUTED = '#6b6560';
    private const L = 18.0;
    private const R = 192.0;
    private const MONTHS = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    /**
     * @param array<string, mixed> $slip  Payroll::slipRow()
     * @param array<string, mixed> $run   hr_payroll_runs row
     * @param array<string, mixed> $e     hr_employees row
     */
    public static function render(Db $db, array $slip, array $run, array $e): string
    {
        $store = self::store($db, (int) $run['outlet_id']);
        $draft = $run['status'] !== 'final';
        $pdf = new Pdf('Slip Gaji ' . $slip['employee_name'] . ' ' . $run['run_no']);

        // Header: logo, store, title
        $pdf->jpeg(HR_ROOT . '/src/assets/logo-dokumen.jpg', self::L, 13, 34, 20.8);
        $pdf->text(self::L + 39, 21, $store['name'], 15, true);
        $y = 26.5;
        foreach (array_filter([$store['address'], $store['phone'] !== '' ? 'Telp. ' . $store['phone'] : '']) as $line) {
            foreach (array_slice($pdf->wrap($line, 74, 8.5), 0, 2) as $l) {
                $pdf->text(self::L + 39, $y, $l, 8.5, false, 'L', self::MUTED);
                $y += 4;
            }
        }
        $pdf->text(self::R, 21, 'SLIP GAJI', 18, true, 'R', self::BRAND);
        $pdf->text(self::R, 26.5, 'No. ' . $run['run_no'] . '-' . $slip['id'], 9, false, 'R', self::MUTED);
        $pdf->line(self::L, 38, self::R, 38, 0.6, self::BRAND);

        // Who and when
        $y = 46;
        $col = (self::R - self::L) / 2;
        $rows = [
            ['Nama', (string) $slip['employee_name'], 'Periode', self::period((string) $run['period_start'], (string) $run['period_end'])],
            ['Jabatan', (string) ($e['position'] ?? '') ?: '-', 'Jenis gaji', (string) $slip['pay_type_label']],
            ['Mulai kerja', !empty($e['start_date']) ? self::date((string) $e['start_date']) : '-', 'Disahkan', $run['finalized_at'] ? self::date(self::local((string) $run['finalized_at'])) : 'Belum disahkan'],
        ];
        foreach ($rows as [$k1, $v1, $k2, $v2]) {
            $pdf->text(self::L, $y, $k1, 9.5, false, 'L', self::MUTED);
            $pdf->text(self::L + 24, $y, self::fit($pdf, $v1, $col - 28, 9.5, true), 9.5, true);
            $pdf->text(self::L + $col + 4, $y, $k2, 9.5, false, 'L', self::MUTED);
            $pdf->text(self::L + $col + 26, $y, self::fit($pdf, $v2, $col - 26, 9.5, true), 9.5, true);
            $y += 6;
        }

        // Attendance of the period
        $s = $slip['stats'];
        $cells = [
            ['Hari hadir', $s['days_present'] . ' hari'], ['Jam kerja', self::hm((int) $s['worked_minutes'])],
            ['Terlambat', $s['late_count'] . ' kali'], ['Lembur', self::hm((int) $s['overtime_minutes'])], ['Tidak hadir', $s['absent_days'] . ' hari'],
        ];
        $y += 1;
        $pdf->box(self::L, $y, self::R - self::L, 15, '#faf7f5', '#e7e2de');
        $w = (self::R - self::L) / count($cells);
        foreach ($cells as $i => [$k, $v]) {
            $cx = self::L + $w * ($i + 0.5);
            $pdf->text($cx, $y + 6, $k, 8.5, false, 'C', self::MUTED);
            $pdf->text($cx, $y + 11.5, $v, 10.5, true, 'C');
        }
        $y += 23;

        // Earnings and deductions
        $earn = array_values(array_filter($slip['lines'], static fn (array $l): bool => $l['kind'] === 'earning'));
        $ded = array_values(array_filter($slip['lines'], static fn (array $l): bool => $l['kind'] === 'deduction'));
        $y = self::table($pdf, $y, 'PENDAPATAN', $earn, 'Jumlah pendapatan', (string) $slip['gross'], $run, $slip);
        $y = self::table($pdf, $y + 5, 'POTONGAN', $ded, 'Jumlah potongan', (string) $slip['deductions'], $run, $slip);

        // Net
        $y += 5;
        [$y] = self::room($pdf, $y, 62, $run, $slip);
        $pdf->box(self::L, $y, self::R - self::L, 18, self::BRAND);
        $pdf->text(self::L + 5, $y + 7.5, 'GAJI BERSIH DITERIMA', 10, true, 'L', '#ffffff');
        $words = self::words((string) $slip['net']);
        if ($words !== '') {
            $pdf->text(self::L + 5, $y + 13, self::fit($pdf, 'Terbilang: ' . $words . ' rupiah', 112, 8), 8, false, 'L', '#ffffff');
        }
        $pdf->text(self::R - 5, $y + 11.5, self::rp((string) $slip['net']), 16, true, 'R', '#ffffff');
        $y += 25;

        // Payments
        $paid = array_values(array_filter($slip['payments'], static fn (array $p): bool => $p['reversed_at'] === null));
        $label = ['paid' => 'LUNAS', 'partial' => 'DIBAYAR SEBAGIAN', 'unpaid' => 'BELUM DIBAYAR'][$slip['pay_status']] ?? '';
        $pdf->text(self::L, $y, 'Pembayaran', 10, true);
        $pdf->text(self::R, $y, $draft ? 'DRAF - BELUM SAH' : $label, 10, true, 'R', $slip['pay_status'] === 'paid' && !$draft ? '#15803d' : self::BRAND);
        $y += 5.5;
        foreach (array_slice($paid, 0, 6) as $p) {
            $pdf->text(self::L, $y, self::date((string) $p['paid_on']) . '  -  ' . $p['method'] . ($p['proof_photo'] !== null ? '  (ada bukti)' : ''), 9, false, 'L', self::MUTED);
            $pdf->text(self::R, $y, self::rp((string) $p['amount']), 9, false, 'R');
            $y += 4.8;
        }
        if ($paid === []) {
            $pdf->text(self::L, $y, 'Belum ada pembayaran tercatat.', 9, false, 'L', self::MUTED);
            $y += 4.8;
        } elseif ($slip['pay_status'] === 'partial') {
            $pdf->text(self::L, $y, 'Sisa yang belum dibayar', 9, true);
            $pdf->text(self::R, $y, self::rp(Decimal::sub((string) $slip['net'], (string) $slip['paid_amount'], 2)), 9, true, 'R');
            $y += 4.8;
        }

        // Signatures
        [$y] = self::room($pdf, $y + 8, 40, $run, $slip);
        foreach ([[self::L, 'Dibuat oleh', (string) ($run['finalized_by_name'] ?? $run['created_by_name'] ?? '')], [self::R - 60, 'Diterima oleh', (string) $slip['employee_name']]] as [$x, $k, $n]) {
            $pdf->text($x + 30, $y, $k, 9, false, 'C', self::MUTED);
            $pdf->line($x, $y + 22, $x + 60, $y + 22, 0.25, '#78716c');
            $pdf->text($x + 30, $y + 27, self::fit($pdf, $n, 58, 9.5, true), 9.5, true, 'C');
        }
        self::footer($pdf, $run, $slip);

        return $pdf->output();
    }

    /** @param list<array<string, mixed>> $lines */
    private static function table(Pdf $pdf, float $y, string $title, array $lines, string $totalLabel, string $total, array $run, array $slip): float
    {
        [$y] = self::room($pdf, $y, 24, $run, $slip);
        $pdf->box(self::L, $y - 5, self::R - self::L, 7, '#f3eeea');
        $pdf->text(self::L + 3, $y, $title, 9, true);
        $pdf->text(self::R - 3, $y, 'Jumlah (Rp)', 9, true, 'R');
        $y += 7.5;
        foreach ($lines as $l) {
            [$y] = self::room($pdf, $y, 12, $run, $slip);
            $pdf->text(self::L + 3, $y, self::fit($pdf, (string) $l['label'], 88, 9.5), 9.5);
            if ($l['quantity'] !== null && $l['rate'] !== null && Decimal::cmp((string) $l['quantity'], '1') !== 0) {
                $pdf->text(self::L + 133, $y, self::num((string) $l['quantity']) . ' x ' . self::rp((string) $l['rate'], false), 8.5, false, 'R', self::MUTED);
            }
            $pdf->text(self::R - 3, $y, self::rp((string) $l['amount'], false), 9.5, false, 'R');
            $pdf->line(self::L, $y + 2.2, self::R, $y + 2.2, 0.1, '#e7e2de');
            $y += 6.4;
        }
        if ($lines === []) {
            $pdf->text(self::L + 3, $y, 'Tidak ada', 9.5, false, 'L', self::MUTED);
            $y += 6.4;
        }
        $pdf->text(self::L + 3, $y, $totalLabel, 9.5, true);
        $pdf->text(self::R - 3, $y, self::rp($total, false), 9.5, true, 'R');

        return $y + 5;
    }

    /** Starts a new page when fewer than $need mm are left. @return array{0: float} */
    private static function room(Pdf $pdf, float $y, float $need, array $run, array $slip): array
    {
        if ($y + $need <= Pdf::H - 22) {
            return [$y];
        }
        self::footer($pdf, $run, $slip);
        $pdf->addPage();
        $pdf->text(self::L, 18, 'Slip Gaji ' . $slip['employee_name'] . ' (lanjutan)', 9, true, 'L', self::MUTED);

        return [30.0];
    }

    private static function footer(Pdf $pdf, array $run, array $slip): void
    {
        $pdf->line(self::L, Pdf::H - 16, self::R, Pdf::H - 16, 0.15);
        $pdf->text(self::L, Pdf::H - 11.5, 'Slip ini dibuat otomatis oleh Van Damik Karyawan. Simpan sebagai bukti.', 7.5, false, 'L', self::MUTED);
        $pdf->text(self::R, Pdf::H - 11.5, 'Dicetak ' . self::date(self::local(Support::nowUtc())) . ' - Halaman ' . $pdf->pageCount(), 7.5, false, 'R', self::MUTED);
    }

    /** Store name and address as printed on the POS receipt. @return array{name: string, address: string, phone: string} */
    private static function store(Db $db, int $outletId): array
    {
        $out = ['name' => 'Van Damik', 'address' => '', 'phone' => ''];
        $keys = "setting_key IN ('store_name', 'store_address', 'store_phone')";
        $read = static function (array $rows) use (&$out): void {
            foreach ($rows as $r) {
                $v = json_decode((string) $r['setting_value'], true);
                if (is_string($v) && trim($v) !== '') {
                    $out[substr((string) $r['setting_key'], 6)] = trim(str_replace("\n", ', ', $v));
                }
            }
        };
        try {
            $read($db->all("SELECT setting_key, setting_value FROM pos_settings WHERE $keys"));
            if ($outletId !== 1) {
                $o = Outlet::get($outletId);
                $out['address'] = $o['location_kind'] === 'address' ? (string) $o['location_text'] : '';
                $out['phone'] = (string) $o['phone'];
            }
            $read($db->all("SELECT setting_key, setting_value FROM pos_outlet_settings WHERE outlet_id = ? AND $keys", [$outletId]));
        } catch (\PDOException) {
            // POS not installed: keep the name only.
        }

        return $out;
    }

    private static function fit(Pdf $pdf, string $text, float $width, float $size, bool $bold = false): string
    {
        while ($text !== '' && $pdf->width($text, $size, $bold) > $width) {
            $text = mb_substr(rtrim($text, '.'), 0, -2) . '...';
            if (mb_strlen($text) <= 4) {
                break;
            }
        }

        return $text;
    }

    private static function rp(string $amount, bool $prefix = true): string
    {
        $n = number_format(abs((float) $amount), 0, ',', '.');

        return ((float) $amount < 0 ? '-' : '') . ($prefix ? 'Rp ' : '') . $n;
    }

    private static function num(string $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    }

    private static function hm(int $minutes): string
    {
        return intdiv($minutes, 60) . ' jam' . ($minutes % 60 ? ' ' . $minutes % 60 . ' mnt' : '');
    }

    private static function local(string $utc): string
    {
        return (new \DateTimeImmutable($utc . ' UTC'))->setTimezone(Support::timezone())->format('Y-m-d');
    }

    /** Short enough for half a line: "1 - 30 Nov 2026", "26 Nov - 25 Des 2026", "26 Des 2026 - 25 Jan 2027". */
    private static function period(string $from, string $to): string
    {
        [$y1, $m1, $d1] = array_map('intval', explode('-', substr($from, 0, 10)));
        [$y2, $m2, $d2] = array_map('intval', explode('-', substr($to, 0, 10)));
        $mon = static fn (int $m): string => substr(self::MONTHS[$m], 0, 3);
        $end = $d2 . ' ' . $mon($m2) . ' ' . $y2;
        if ($y1 !== $y2) {
            return $d1 . ' ' . $mon($m1) . ' ' . $y1 . ' - ' . $end;
        }
        if ($m1 !== $m2) {
            return $d1 . ' ' . $mon($m1) . ' - ' . $end;
        }

        return $d1 === $d2 ? $end : $d1 . ' - ' . $end;
    }

    private static function date(string $ymd): string
    {
        return (int) substr($ymd, 8, 2) . ' ' . (self::MONTHS[(int) substr($ymd, 5, 2)] ?? '') . ' ' . substr($ymd, 0, 4);
    }

    /** 1250000 → "satu juta dua ratus lima puluh ribu" (whole rupiah). */
    public static function words(string $amount): string
    {
        $n = (int) round((float) $amount);
        if ($n <= 0 || $n >= 1_000_000_000_000) {
            return '';
        }
        $small = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
        $say = static function (int $x) use (&$say, $small): string {
            $s = match (true) {
                $x < 12 => $small[$x],
                $x < 20 => $small[$x - 10] . ' belas',
                $x < 100 => $small[intdiv($x, 10)] . ' puluh ' . $say($x % 10),
                $x < 200 => 'seratus ' . $say($x - 100),
                $x < 1000 => $small[intdiv($x, 100)] . ' ratus ' . $say($x % 100),
                $x < 2000 => 'seribu ' . $say($x - 1000),
                $x < 1_000_000 => $say(intdiv($x, 1000)) . ' ribu ' . $say($x % 1000),
                $x < 1_000_000_000 => $say(intdiv($x, 1_000_000)) . ' juta ' . $say($x % 1_000_000),
                default => $say(intdiv($x, 1_000_000_000)) . ' miliar ' . $say($x % 1_000_000_000),
            };

            return trim($s);
        };

        return trim((string) preg_replace('/\s+/', ' ', $say($n)));
    }
}
