<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Decimal;
use VanDamik\Karyawan\Core\Input;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/**
 * Payroll from attendance and the pay settings the Owner/Admin entered per employee.
 * Nothing is invented: every line below comes from one setting.
 *
 *   Bulanan  : gaji pokok = nominal bulanan (satu kali per periode gaji)
 *   Harian   : nominal × hari hadir (+ hari izin/cuti yang ditandai dibayar)
 *   Per jam  : nominal × jam kerja tercatat (+ jam terjadwal pada hari izin/cuti dibayar)
 *   Lembur   : upah lembur per jam × jam lembur (hanya bila lembur diaktifkan)
 *   Tunjangan/potongan tetap : per periode, atau × hari hadir
 *   Potongan terlambat : per menit × menit terlambat, atau per kejadian × jumlah terlambat
 *   Potongan tidak hadir : nominal × hari terjadwal yang tidak hadir tanpa izin dibayar
 *
 * Three different numbers, never mixed up:
 *   estimate (live, from the current period so far) → payslip net (fixed when the run is final)
 *   → payments actually made (recorded one by one; corrected only by reversal).
 *
 * A working day counts only after its session is complete: cashier closed, closing report sent, clocked out (Flow).
 * A session that is still open is shown as "belum lengkap", is not counted yet, and keeps the run from being made
 * final. A run belongs to one outlet and holds the employees whose home is that outlet; a payslip always covers all
 * attendance of the employee, also in another outlet, so nothing is paid twice.
 */
final class Payroll
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    // ------------------------------------------------------------------ calculation

    /** Pay period that contains $date for this employee. @return array{0: string, 1: string} */
    public static function periodFor(array $e, string $date): array
    {
        $d = new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC'));
        $startDay = max(1, (int) $e['period_start_day']);
        if ($e['pay_period'] === 'weekly') {
            $weekday = min(7, $startDay);
            $diff = ((int) $d->format('N') - $weekday + 7) % 7;
            $start = $d->modify("-$diff days");

            return [$start->format('Y-m-d'), $start->modify('+6 days')->format('Y-m-d')];
        }
        $start = $d->setDate((int) $d->format('Y'), (int) $d->format('n'), $startDay);
        if ((int) $d->format('j') < $startDay) {
            $start = $start->modify('-1 month');
        }

        return [$start->format('Y-m-d'), $start->modify('+1 month')->modify('-1 day')->format('Y-m-d')];
    }

    /**
     * @return array{stats: array<string, int>, lines: list<array<string, mixed>>, gross: string, deductions: string, net: string}
     */
    public function compute(array $e, string $from, string $to): array
    {
        $eid = (int) $e['id'];
        $today = Support::today();
        $sched = new Schedule($this->db, [$eid], $from, $to);
        $att = [];
        foreach ($this->db->all('SELECT * FROM hr_attendance WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$eid, $from, $to]) as $a) {
            $att[(string) $a['work_date']] = $a;
        }
        $abs = [];
        foreach ($this->db->all('SELECT * FROM hr_absences WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$eid, $from, $to]) as $a) {
            $abs[(string) $a['work_date']] = $a;
        }
        $s = ['scheduled_days' => 0, 'days_present' => 0, 'absent_days' => 0, 'excused_days' => 0, 'paid_excused_days' => 0,
            'unpaid_excused_days' => 0, 'paid_excused_minutes' => 0, 'worked_minutes' => 0, 'late_minutes' => 0, 'late_count' => 0, 'overtime_minutes' => 0, 'open_days' => 0];
        foreach ($att as $a) {
            if ($a['status'] === 'open') {
                $s['open_days']++;
                continue;
            }
            $s['days_present']++;
            $s['worked_minutes'] += (int) ($a['worked_minutes'] ?? 0);
            $s['late_minutes'] += (int) $a['late_minutes'];
            $s['late_count'] += $a['status_in'] === 'late' ? 1 : 0;
            $s['overtime_minutes'] += (int) $a['overtime_minutes'];
        }
        foreach (Schedule::dates($from, $to) as $date) {
            if ($e['start_date'] !== null && $date < $e['start_date']) {
                continue;
            }
            $plan = $sched->forDate($eid, $date);
            if (!$plan['scheduled']) {
                continue;
            }
            $s['scheduled_days']++;
            // Only finished days count as absences (today is not over yet).
            if (isset($att[$date]) || $date >= $today) {
                continue;
            }
            if (isset($abs[$date])) {
                $s['excused_days']++;
                if ((bool) $abs[$date]['paid']) {
                    $s['paid_excused_days']++;
                    $s['paid_excused_minutes'] += Schedule::minutes($plan['start'], $plan['end']);
                } else {
                    $s['unpaid_excused_days']++;
                }
            } else {
                $s['absent_days']++;
            }
        }

        $lines = [];
        $add = static function (string $kind, string $code, string $label, ?string $qty, ?string $rate, string $amount) use (&$lines): void {
            $amount = Decimal::round($amount, 2);
            if (Decimal::isZero($amount)) {
                return;
            }
            $lines[] = ['kind' => $kind, 'code' => $code, 'label' => $label, 'quantity' => $qty, 'rate' => $rate, 'amount' => $amount, 'is_manual' => false];
        };
        $rate = Decimal::round((string) $e['pay_amount'], 2);
        $hours = static fn (int $minutes): string => Decimal::div((string) $minutes, '60', 4);
        $money = static fn (string $a, string $b): string => Decimal::round(Decimal::mul($a, $b, 6), 2);
        switch ($e['pay_type']) {
            case 'monthly':
                $add('earning', 'base', 'Gaji pokok bulanan', '1', $rate, $rate);
                break;
            case 'daily':
                $add('earning', 'base', 'Gaji harian × hari hadir', (string) $s['days_present'], $rate, $money($rate, (string) $s['days_present']));
                $add('earning', 'paid_leave', 'Izin/cuti dibayar × hari', (string) $s['paid_excused_days'], $rate, $money($rate, (string) $s['paid_excused_days']));
                break;
            case 'hourly':
                $h = $hours($s['worked_minutes']);
                $add('earning', 'base', 'Gaji per jam × jam kerja', Decimal::round($h, 2), $rate, $money($rate, $h));
                $ph = $hours($s['paid_excused_minutes']);
                $add('earning', 'paid_leave', 'Izin/cuti dibayar × jam terjadwal', Decimal::round($ph, 2), $rate, $money($rate, $ph));
                break;
        }
        if ((bool) $e['overtime_enabled'] && $s['overtime_minutes'] > 0) {
            $oh = $hours($s['overtime_minutes']);
            $or = Decimal::round((string) $e['overtime_rate'], 2);
            $add('earning', 'overtime', 'Lembur × jam', Decimal::round($oh, 2), $or, $money($or, $oh));
        }
        foreach ($this->db->all('SELECT * FROM hr_pay_components WHERE employee_id = ? AND is_active = 1 ORDER BY kind, name', [$eid]) as $c) {
            $amt = Decimal::round((string) $c['amount'], 2);
            $kind = $c['kind'] === 'allowance' ? 'earning' : 'deduction';
            if ($c['basis'] === 'per_present_day') {
                $add($kind, 'component', $c['name'] . ' × hari hadir', (string) $s['days_present'], $amt, $money($amt, (string) $s['days_present']));
            } else {
                $add($kind, 'component', (string) $c['name'], '1', $amt, $amt);
            }
        }
        $lateAmt = Decimal::round((string) $e['late_deduction_amount'], 2);
        if ($e['late_deduction_mode'] === 'per_minute') {
            $add('deduction', 'late', 'Potongan terlambat × menit', (string) $s['late_minutes'], $lateAmt, $money($lateAmt, (string) $s['late_minutes']));
        } elseif ($e['late_deduction_mode'] === 'per_late') {
            $add('deduction', 'late', 'Potongan terlambat × kejadian', (string) $s['late_count'], $lateAmt, $money($lateAmt, (string) $s['late_count']));
        }
        $absAmt = Decimal::round((string) $e['absence_deduction_amount'], 2);
        $absDays = $s['absent_days'] + $s['unpaid_excused_days'];
        $add('deduction', 'absence', 'Potongan tidak hadir × hari', (string) $absDays, $absAmt, $money($absAmt, (string) $absDays));

        return ['stats' => $s] + self::totals($lines);
    }

    /** @return array{lines: list<array<string, mixed>>, gross: string, deductions: string, net: string} */
    private static function totals(array $lines): array
    {
        $gross = '0';
        $ded = '0';
        foreach ($lines as $l) {
            if ($l['kind'] === 'earning') {
                $gross = Decimal::add($gross, (string) $l['amount'], 2);
            } else {
                $ded = Decimal::add($ded, (string) $l['amount'], 2);
            }
        }

        return ['lines' => $lines, 'gross' => $gross, 'deductions' => $ded, 'net' => Decimal::sub($gross, $ded, 2)];
    }

    /** Live estimate for the current period (so far). */
    public function estimate(array $e): array
    {
        [$from, $to] = self::periodFor($e, Support::today());
        $c = $this->compute($e, $from, $to);

        return ['period_start' => $from, 'period_end' => $to, 'is_estimate' => true, 'pay_type' => $e['pay_type'],
            'pay_type_label' => Employees::PAY_TYPES[$e['pay_type']] ?? $e['pay_type'], 'configured' => $e['pay_type'] !== 'none'] + $c;
    }

    // ------------------------------------------------------------------ runs

    public function runs(int $limit, int $offset, int $page): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin melihat penggajian.');
        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM hr_payroll_runs WHERE ' . Outlet::sql());
        $rows = $this->db->all(
            "SELECT r.*, COUNT(p.id) AS n, COALESCE(SUM(p.net), 0) AS net, COALESCE(SUM(p.paid_amount), 0) AS paid
             FROM hr_payroll_runs r LEFT JOIN hr_payslips p ON p.run_id = r.id WHERE " . Outlet::sql('r.outlet_id') . " GROUP BY r.id ORDER BY r.period_start DESC, r.id DESC LIMIT $limit OFFSET $offset"
        );

        return ['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'number' => $r['run_no'], 'outlet_name' => Outlet::name($r['outlet_id']), 'period_start' => $r['period_start'], 'period_end' => $r['period_end'],
            'status' => $r['status'], 'note' => $r['note'], 'employees' => (int) $r['n'], 'net' => (string) $r['net'], 'paid' => (string) $r['paid'],
            'created_by_name' => $r['created_by_name'], 'finalized_at' => $r['finalized_at'],
        ], $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    public function createRun(array $data): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin menghitung gaji.');
        $outletId = Outlet::id();
        $in = new Input($data);
        $from = $in->date('period_start', true, 'Awal periode');
        $to = $in->date('period_end', true, 'Akhir periode');
        $note = $in->str('note', 500, false, 'Catatan');
        $ids = array_map('intval', array_filter($in->list('employee_ids', false, 500, 'Karyawan'), 'is_numeric'));
        if ($from !== null && $to !== null) {
            if ($to < $from) {
                $in->error('period_end', 'Akhir periode harus setelah awal periode.');
            } elseif (count(Schedule::dates($from, $to)) > 62) {
                $in->error('period_end', 'Satu periode maksimal 62 hari.');
            }
        }
        $in->done();
        $employees = $ids === []
            ? Employees::withoutManagers($this->db, $this->db->all("SELECT * FROM hr_employees WHERE outlet_id = ? AND deleted_at IS NULL AND status = 'active' AND pay_type <> 'none' ORDER BY full_name", [$outletId]))
            : $this->db->all('SELECT * FROM hr_employees WHERE outlet_id = ? AND id IN (' . implode(',', $ids) . ') ORDER BY full_name', [$outletId]);
        if ($employees === []) {
            throw ApiException::validation(['employee_ids' => 'Belum ada karyawan aktif dengan jenis gaji yang sudah diatur.']);
        }
        $overlap = $this->db->all(
            'SELECT DISTINCT p.employee_name, r.run_no FROM hr_payslips p JOIN hr_payroll_runs r ON r.id = p.run_id
             WHERE p.employee_id IN (' . implode(',', array_map(static fn (array $e): int => (int) $e['id'], $employees)) . ') AND r.period_start <= ? AND r.period_end >= ?',
            [$to, $from]
        );
        if ($overlap !== []) {
            throw ApiException::conflict('Periode ini bertumpuk dengan penggajian lain untuk: ' . implode(', ', array_map(static fn (array $o): string => $o['employee_name'] . ' (' . $o['run_no'] . ')', $overlap)) . '.', 'period_overlap');
        }
        $id = $this->db->transaction(function () use ($from, $to, $note, $employees, $outletId): int {
            $number = Support::nextNumber($this->db, 'hr_sequences', 'PAY', 'GJ');
            $id = $this->db->insert(
                'INSERT INTO hr_payroll_runs (outlet_id, run_no, period_start, period_end, status, note, created_by, created_by_name) VALUES (?, ?, ?, ?, \'draft\', ?, ?, ?)',
                [$outletId, $number, $from, $to, $note, $this->actor->userId, $this->actor->name]
            );
            foreach ($employees as $e) {
                $slip = $this->db->insert('INSERT INTO hr_payslips (run_id, employee_id, employee_name, pay_type, pay_amount) VALUES (?, ?, ?, ?, ?)',
                    [$id, (int) $e['id'], $e['full_name'], $e['pay_type'], $e['pay_amount']]);
                $this->fill($slip, $e, (string) $from, (string) $to);
            }
            $this->audit->record('payroll.created', 'payroll', $id, $number, ['period' => "$from s/d $to", 'employees' => count($employees)]);

            return $id;
        });

        return $this->getRun($id);
    }

    /** Recalculates the automatic lines of every payslip in a draft run (manual lines stay). */
    public function recompute(int $runId): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin menghitung gaji.');
        $this->db->transaction(function () use ($runId): void {
            $run = $this->draftRun($runId);
            $this->recalculate($run);
            $this->audit->record('payroll.recomputed', 'payroll', $runId, (string) $run['run_no']);
        });

        return $this->getRun($runId);
    }

    public function addLine(int $payslipId, array $data): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin mengubah gaji.');
        $in = new Input($data);
        $kind = $in->enum('kind', ['earning', 'deduction'], null, 'Jenis');
        $label = $in->str('label', 120, true, 'Keterangan');
        $amount = $in->dec('amount', 2, true, '0', true, '999999999999', 'Nominal');
        $in->done();
        $p = $this->slip($payslipId);
        $this->db->transaction(function () use ($p, $kind, $label, $amount): void {
            $run = $this->draftRun((int) $p['run_id']);
            $this->db->insert('INSERT INTO hr_payslip_lines (payslip_id, kind, code, label, amount, is_manual, sort_order, created_by) VALUES (?, ?, \'manual\', ?, ?, 1, 900, ?)',
                [(int) $p['id'], $kind, $label, $amount, $this->actor->userId]);
            $this->refresh((int) $p['id']);
            $this->audit->record('payroll.line_added', 'payslip', (int) $p['id'], $p['employee_name'] . ' — ' . $run['run_no'], compact('kind', 'label', 'amount'));
        });

        return $this->getRun((int) $p['run_id']);
    }

    public function removeLine(int $lineId): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin mengubah gaji.');
        $l = $this->db->one('SELECT l.*, p.run_id, p.employee_name FROM hr_payslip_lines l JOIN hr_payslips p ON p.id = l.payslip_id WHERE l.id = ?', [$lineId])
            ?? throw ApiException::notFound('Baris tidak ditemukan.');
        $this->run((int) $l['run_id']);
        if (!(bool) $l['is_manual']) {
            throw ApiException::conflict('Baris otomatis tidak bisa dihapus. Ubah pengaturan gaji karyawan lalu hitung ulang.', 'auto_line');
        }
        $this->db->transaction(function () use ($l): void {
            $run = $this->draftRun((int) $l['run_id']);
            $this->db->run('DELETE FROM hr_payslip_lines WHERE id = ?', [(int) $l['id']]);
            $this->refresh((int) $l['payslip_id']);
            $this->audit->record('payroll.line_removed', 'payslip', (int) $l['payslip_id'], $l['employee_name'] . ' — ' . $run['run_no'], ['label' => $l['label'], 'amount' => $l['amount']]);
        });

        return $this->getRun((int) $l['run_id']);
    }

    public function finalize(int $runId): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin memfinalkan gaji.');
        $this->db->transaction(function () use ($runId): void {
            $run = $this->draftRun($runId);
            $open = $this->openSessions($run);
            if ($open !== []) {
                throw new ApiException(409, 'sessions_open', 'Belum bisa difinalkan: ' . count($open) . ' sesi kerja pada periode ini belum selesai (' . implode(', ', array_map(static fn (array $o): string => $o['employee_name'] . ' ' . $o['work_date'], array_slice($open, 0, 5))) . '). Selesaikan tutup toko dan absen pulangnya, atau tutup lewat menu Absensi.', ['sessions' => $open]);
            }
            $this->recalculate($run);
            $this->db->run("UPDATE hr_payroll_runs SET status = 'final', finalized_by = ?, finalized_by_name = ?, finalized_at = UTC_TIMESTAMP() WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $runId]);
            $sum = $this->db->one('SELECT COUNT(*) AS n, COALESCE(SUM(net), 0) AS net FROM hr_payslips WHERE run_id = ?', [$runId]);
            $this->audit->record('payroll.finalized', 'payroll', $runId, (string) $run['run_no'], ['employees' => (int) $sum['n'], 'net' => (string) $sum['net']]);
        });

        return $this->getRun($runId);
    }

    public function deleteRun(int $runId): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin menghapus penggajian.');
        $this->db->transaction(function () use ($runId): void {
            $run = $this->draftRun($runId);
            $this->db->run('DELETE FROM hr_payroll_runs WHERE id = ?', [$runId]);
            $this->audit->record('payroll.deleted', 'payroll', $runId, (string) $run['run_no'], ['period' => $run['period_start'] . ' s/d ' . $run['period_end']]);
        });

        return ['deleted' => true];
    }

    public function getRun(int $runId): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin melihat penggajian.');
        $r = $this->run($runId);
        $slips = $this->db->all('SELECT * FROM hr_payslips WHERE run_id = ? ORDER BY employee_name', [$runId]);

        return [
            'id' => (int) $r['id'], 'number' => $r['run_no'], 'outlet_name' => Outlet::name($r['outlet_id']), 'period_start' => $r['period_start'], 'period_end' => $r['period_end'],
            'open_sessions' => $r['status'] === 'draft' ? $this->openSessions($r) : [],
            'status' => $r['status'], 'note' => $r['note'], 'created_by_name' => $r['created_by_name'], 'finalized_by_name' => $r['finalized_by_name'],
            'finalized_at' => $r['finalized_at'],
            'payslips' => array_map(fn (array $p): array => $this->slipRow($p), $slips),
            'totals' => [
                'net' => array_reduce($slips, static fn (string $c, array $p): string => Decimal::add($c, (string) $p['net'], 2), '0'),
                'paid' => array_reduce($slips, static fn (string $c, array $p): string => Decimal::add($c, (string) $p['paid_amount'], 2), '0'),
            ],
        ];
    }

    // ------------------------------------------------------------------ payments

    /** @param array<string, mixed>|null $file optional proof of payment (photo or screenshot of the transfer) */
    public function addPayment(int $payslipId, array $data, ?array $file = null, ?Photos $photos = null): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin mencatat pembayaran gaji.');
        $in = new Input($data);
        $amount = $in->dec('amount', 2, true, '0', true, '999999999999', 'Nominal');
        $paidOn = $in->date('paid_on', true, 'Tanggal bayar');
        $method = $in->str('method', 60, true, 'Cara bayar');
        $note = $in->str('note', 255, false, 'Catatan');
        $key = $in->str('idempotency_key', 64, true, 'Kunci');
        $staged = $in->int('photo_id', false, 1, PHP_INT_MAX, 'Foto');
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci tidak valid.');
        }
        $in->done();
        $existing = $this->db->one('SELECT payslip_id FROM hr_payments WHERE idempotency_key = ?', [$key]);
        if ($existing !== null) {
            return $this->getRun((int) $this->slip((int) $existing['payslip_id'])['run_id']);
        }
        $runId = $this->db->transaction(function () use ($payslipId, $amount, $paidOn, $method, $note, $key, $staged, $file, $photos): int {
            $p = $this->db->one('SELECT * FROM hr_payslips WHERE id = ? FOR UPDATE', [$payslipId]) ?? throw ApiException::notFound('Slip gaji tidak ditemukan.');
            $run = $this->run((int) $p['run_id']);
            if (($run['status'] ?? '') !== 'final') {
                throw ApiException::conflict('Finalkan penggajian terlebih dahulu sebelum mencatat pembayaran.', 'run_not_final');
            }
            $remaining = Decimal::sub((string) $p['net'], (string) $p['paid_amount'], 2);
            if (Decimal::cmp((string) $amount, $remaining) > 0) {
                throw ApiException::validation(['amount' => 'Nominal melebihi sisa gaji yang belum dibayar (Rp' . number_format((float) $remaining, 0, ',', '.') . ').']);
            }
            $id = $this->db->insert(
                'INSERT INTO hr_payments (payslip_id, employee_id, amount, paid_on, method, note, idempotency_key, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$payslipId, (int) $p['employee_id'], $amount, $paidOn, $method, $note, $key, $this->actor->userId, $this->actor->name]
            );
            $proof = null;
            if (($staged !== null || $file !== null) && $photos !== null) {
                $proof = Outlet::within((int) $run['outlet_id'], static fn (): int => self::proof($photos, $staged, $file, $id));
                $this->db->run('UPDATE hr_payments SET proof_photo_id = ? WHERE id = ?', [$proof, $id]);
            }
            $this->refresh($payslipId);
            $this->audit->record('payroll.paid', 'payslip', $payslipId, $p['employee_name'] . ' — ' . $run['run_no'],
                ['payment_id' => $id, 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $method, 'proof' => $proof !== null]);

            return (int) $p['run_id'];
        });

        return $this->getRun($runId);
    }

    /** Adds or replaces the proof of an existing payment. */
    public function setProof(int $paymentId, array $data, ?array $file, Photos $photos): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin mencatat pembayaran gaji.');
        $in = new Input($data);
        $staged = $in->int('photo_id', false, 1, PHP_INT_MAX, 'Foto');
        $in->done();
        $runId = $this->db->transaction(function () use ($paymentId, $staged, $file, $photos): int {
            $pay = $this->db->one('SELECT * FROM hr_payments WHERE id = ? FOR UPDATE', [$paymentId]) ?? throw ApiException::notFound('Pembayaran tidak ditemukan.');
            if ($pay['reversed_at'] !== null) {
                throw ApiException::conflict('Pembayaran ini sudah dibatalkan.', 'already_reversed');
            }
            $p = $this->slip((int) $pay['payslip_id']);
            $proof = Outlet::within((int) $this->run((int) $p['run_id'])['outlet_id'], static fn (): int => self::proof($photos, $staged, $file, $paymentId));
            if ($pay['proof_photo_id'] !== null) {
                $photos->softDelete((int) $pay['proof_photo_id']);
            }
            $this->db->run('UPDATE hr_payments SET proof_photo_id = ? WHERE id = ?', [$proof, $paymentId]);
            $this->audit->record('payroll.proof_added', 'payslip', (int) $p['id'], (string) $p['employee_name'], ['payment_id' => $paymentId, 'amount' => $pay['amount']]);

            return (int) $p['run_id'];
        });

        return $this->getRun($runId);
    }

    /** The proof was sent while the form was being filled in (photo_id), or comes along with it. */
    private static function proof(Photos $photos, ?int $staged, ?array $file, int $paymentId): int
    {
        return $staged !== null ? (int) $photos->claim($staged, 'payment_proof', 'payment_proof', $paymentId)['id'] : (int) $photos->store($file, 'payment_proof', $paymentId)['id'];
    }

    public function reversePayment(int $paymentId, array $data): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin membatalkan pembayaran gaji.');
        $in = new Input($data);
        $reason = $in->str('reason', 255, true, 'Alasan');
        $in->done();
        $runId = $this->db->transaction(function () use ($paymentId, $reason): int {
            $pay = $this->db->one('SELECT * FROM hr_payments WHERE id = ? FOR UPDATE', [$paymentId]) ?? throw ApiException::notFound('Pembayaran tidak ditemukan.');
            if ($pay['reversed_at'] !== null) {
                throw ApiException::conflict('Pembayaran ini sudah dibatalkan.', 'already_reversed');
            }
            $p = $this->db->one('SELECT * FROM hr_payslips WHERE id = ? FOR UPDATE', [(int) $pay['payslip_id']]) ?? [];
            $this->run((int) ($p['run_id'] ?? 0));
            $this->db->run('UPDATE hr_payments SET reversed_at = UTC_TIMESTAMP(), reversed_by_name = ?, reverse_reason = ? WHERE id = ?', [$this->actor->name, $reason, $paymentId]);
            $this->refresh((int) $pay['payslip_id']);
            $this->audit->record('payroll.payment_reversed', 'payslip', (int) $pay['payslip_id'], (string) ($p['employee_name'] ?? ''), ['payment_id' => $paymentId, 'amount' => $pay['amount'], 'reason' => $reason]);

            return (int) $p['run_id'];
        });

        return $this->getRun($runId);
    }

    // ------------------------------------------------------------------ employee self-service

    /** The signed-in employee's own pay: configured salary, live estimate, final payslips, payments. */
    public function mine(): array
    {
        $this->actor->require('self.work', 'Anda tidak memiliki izin.');
        $e = Employees::byUser($this->db, $this->actor->userId) ?? throw ApiException::conflict('Akun Anda belum terdaftar sebagai karyawan.', 'not_employee');
        $slips = $this->db->all(
            "SELECT p.*, r.run_no, r.period_start, r.period_end, r.finalized_at FROM hr_payslips p JOIN hr_payroll_runs r ON r.id = p.run_id
             WHERE p.employee_id = ? AND r.status = 'final' ORDER BY r.period_start DESC LIMIT 24",
            [(int) $e['id']]
        );

        return [
            'employee' => (new Employees($this->db, $this->actor, $this->audit))->row($e),
            'estimate' => $this->estimate($e),
            'payslips' => array_map(fn (array $p): array => $this->slipRow($p) + ['number' => $p['run_no'], 'period_start' => $p['period_start'], 'period_end' => $p['period_end'], 'finalized_at' => $p['finalized_at']], $slips),
        ];
    }

    /** The payslip as an A4 PDF: for who manages pay (also drafts) and for the employee it belongs to (final only). @return array{0: string, 1: string} [file name, content] */
    public function slipPdf(int $payslipId): array
    {
        $p = $this->db->one('SELECT * FROM hr_payslips WHERE id = ?', [$payslipId]);
        $run = $p !== null ? $this->db->one('SELECT * FROM hr_payroll_runs WHERE id = ?', [(int) $p['run_id']]) : null;
        $e = $p !== null ? $this->db->one('SELECT * FROM hr_employees WHERE id = ?', [(int) $p['employee_id']]) : null;
        $own = $e !== null && (int) $e['user_id'] === $this->actor->userId && ($run['status'] ?? '') === 'final';
        if ($p === null || $run === null || $e === null || (!$own && (!$this->actor->can('payroll.manage') || !Outlet::permits($run['outlet_id'])))) {
            throw ApiException::notFound('Slip gaji tidak ditemukan.');
        }
        $name = 'Slip-Gaji-' . $p['employee_name'] . '-' . $run['period_start'] . '-sd-' . $run['period_end'] . '.pdf';

        return [$name, PayslipPdf::render($this->db, $this->slipRow($p), $run, $e)];
    }

    // ------------------------------------------------------------------ internals

    private function fill(int $payslipId, array $e, string $from, string $to): void
    {
        $c = $this->compute($e, $from, $to);
        $s = $c['stats'];
        $this->db->run('DELETE FROM hr_payslip_lines WHERE payslip_id = ? AND is_manual = 0', [$payslipId]);
        foreach ($c['lines'] as $i => $l) {
            $this->db->insert('INSERT INTO hr_payslip_lines (payslip_id, kind, code, label, quantity, rate, amount, is_manual, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)',
                [$payslipId, $l['kind'], $l['code'], $l['label'], $l['quantity'], $l['rate'], $l['amount'], $i * 10]);
        }
        $this->db->run(
            'UPDATE hr_payslips SET scheduled_days = ?, days_present = ?, open_days = ?, absent_days = ?, excused_days = ?, worked_minutes = ?, late_minutes = ?, late_count = ?, overtime_minutes = ?, computed_at = UTC_TIMESTAMP() WHERE id = ?',
            [$s['scheduled_days'], $s['days_present'], $s['open_days'], $s['absent_days'], $s['excused_days'], $s['worked_minutes'], $s['late_minutes'], $s['late_count'], $s['overtime_minutes'], $payslipId]
        );
        $this->refresh($payslipId);
    }

    /** Totals from the stored lines, paid amount from the payments that are not reversed. */
    private function refresh(int $payslipId): void
    {
        $lines = $this->db->all('SELECT kind, amount FROM hr_payslip_lines WHERE payslip_id = ?', [$payslipId]);
        $t = self::totals(array_map(static fn (array $l): array => ['kind' => $l['kind'], 'amount' => (string) $l['amount']], $lines));
        $paid = (string) $this->db->scalar('SELECT COALESCE(SUM(amount), 0) FROM hr_payments WHERE payslip_id = ? AND reversed_at IS NULL', [$payslipId]);
        $status = Decimal::isZero($paid) ? 'unpaid' : (Decimal::cmp($paid, $t['net']) >= 0 ? 'paid' : 'partial');
        $this->db->run('UPDATE hr_payslips SET gross = ?, deductions = ?, net = ?, paid_amount = ?, pay_status = ? WHERE id = ?', [$t['gross'], $t['deductions'], $t['net'], $paid, $status, $payslipId]);
    }

    private function draftRun(int $runId): array
    {
        $run = $this->run($runId, true);
        if ($run['status'] !== 'draft') {
            throw ApiException::conflict('Penggajian ini sudah final dan tidak bisa diubah.', 'run_final');
        }

        return $run;
    }

    /** One run of the chosen outlet. */
    private function run(int $runId, bool $lock = false): array
    {
        $run = $this->db->one('SELECT * FROM hr_payroll_runs WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$runId]);
        Outlet::check($run['outlet_id'] ?? 0, 'Penggajian tidak ditemukan.');

        return $run ?? [];
    }

    /** Working days in this run that are not complete yet. @return list<array{employee_name: string, work_date: string}> */
    private function openSessions(array $run): array
    {
        return array_map(static fn (array $r): array => ['employee_name' => (string) $r['employee_name'], 'work_date' => (string) $r['work_date']], $this->db->all(
            "SELECT p.employee_name, a.work_date FROM hr_payslips p JOIN hr_attendance a ON a.employee_id = p.employee_id
             WHERE p.run_id = ? AND a.status = 'open' AND a.work_date BETWEEN ? AND ? ORDER BY a.work_date, p.employee_name",
            [(int) $run['id'], (string) $run['period_start'], (string) $run['period_end']]
        ));
    }

    /** Calculates every payslip of a draft run again from attendance and pay settings. */
    private function recalculate(array $run): void
    {
        foreach ($this->db->all('SELECT * FROM hr_payslips WHERE run_id = ?', [(int) $run['id']]) as $p) {
            $e = $this->db->one('SELECT * FROM hr_employees WHERE id = ?', [(int) $p['employee_id']]) ?? [];
            $this->db->run('UPDATE hr_payslips SET pay_type = ?, pay_amount = ? WHERE id = ?', [$e['pay_type'], $e['pay_amount'], (int) $p['id']]);
            $this->fill((int) $p['id'], $e, (string) $run['period_start'], (string) $run['period_end']);
        }
    }

    private function slip(int $id): array
    {
        $p = $this->db->one('SELECT * FROM hr_payslips WHERE id = ?', [$id]) ?? throw ApiException::notFound('Slip gaji tidak ditemukan.');
        $this->run((int) $p['run_id']);

        return $p;
    }

    private function slipRow(array $p): array
    {
        $id = (int) $p['id'];

        return [
            'id' => $id, 'employee_id' => (int) $p['employee_id'], 'employee_name' => $p['employee_name'],
            'pay_type' => $p['pay_type'], 'pay_type_label' => Employees::PAY_TYPES[$p['pay_type']] ?? $p['pay_type'], 'pay_amount' => (string) $p['pay_amount'],
            'stats' => [
                'scheduled_days' => (int) $p['scheduled_days'], 'days_present' => (int) $p['days_present'], 'open_days' => (int) $p['open_days'], 'absent_days' => (int) $p['absent_days'],
                'excused_days' => (int) $p['excused_days'], 'worked_minutes' => (int) $p['worked_minutes'], 'late_minutes' => (int) $p['late_minutes'],
                'late_count' => (int) $p['late_count'], 'overtime_minutes' => (int) $p['overtime_minutes'],
            ],
            'gross' => (string) $p['gross'], 'deductions' => (string) $p['deductions'], 'net' => (string) $p['net'],
            'paid_amount' => (string) $p['paid_amount'], 'pay_status' => $p['pay_status'],
            'lines' => array_map(static fn (array $l): array => [
                'id' => (int) $l['id'], 'kind' => $l['kind'], 'code' => $l['code'], 'label' => $l['label'],
                'quantity' => $l['quantity'] !== null ? (string) $l['quantity'] : null, 'rate' => $l['rate'] !== null ? (string) $l['rate'] : null,
                'amount' => (string) $l['amount'], 'is_manual' => (bool) $l['is_manual'],
            ], $this->db->all('SELECT * FROM hr_payslip_lines WHERE payslip_id = ? ORDER BY kind = \'deduction\', sort_order, id', [$id])),
            'payments' => array_map(static fn (array $x): array => [
                'id' => (int) $x['id'], 'amount' => (string) $x['amount'], 'paid_on' => $x['paid_on'], 'method' => $x['method'], 'note' => $x['note'],
                'created_by_name' => $x['created_by_name'], 'created_at' => $x['created_at'], 'reversed_at' => $x['reversed_at'],
                'reverse_reason' => $x['reverse_reason'], 'reversed_by_name' => $x['reversed_by_name'],
                'proof_photo' => $x['proof_photo_id'] !== null ? 'photos/' . (int) $x['proof_photo_id'] : null,
            ], $this->db->all('SELECT * FROM hr_payments WHERE payslip_id = ? ORDER BY id', [$id])),
        ];
    }
}
