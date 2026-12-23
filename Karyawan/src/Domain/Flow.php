<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/**
 * The daily operational flow of one employee, computed from real records only. The order is fixed:
 *
 *   BUKA TOKO   1. Absen masuk (selfie) → 2. Buka kasir → 3. Laporan buka toko → selesai
 *   TUTUP TOKO  1. Tutup kasir → 2. Laporan tutup toko → 3. Absen pulang (selfie) → selesai
 *
 * A step only appears for who has to do it (cashier, opening duty, closing duty); store reports and the stock
 * count belong to the outlet and the business date, so a colleague may already have done them. Every rule here
 * is enforced again where the action is saved (Attendance, StoreReports, OpsGate in POS).
 *
 * Closing may not start before the outlet's closing hour (Outlet::closingOpensAt). Until then an employee gets
 * ONLY the allowed time: no steps, no cashier figures, no report.
 *
 * An open attendance stays the current session, also after midnight or after the business date has changed.
 *
 * Step states: done (selesai), current (kerjakan sekarang), blocked (menunggu langkah sebelumnya), skipped (tidak perlu).
 */
final class Flow
{
    public static function openAttendance(Db $db, int $employeeId): ?array
    {
        return $db->one("SELECT * FROM hr_attendance WHERE employee_id = ? AND status = 'open' ORDER BY work_date DESC, id DESC LIMIT 1", [$employeeId]);
    }

    /** The attendance that the "today" screen is about: the open one, else today's. */
    public static function currentAttendance(Db $db, int $employeeId, string $today): ?array
    {
        return self::openAttendance($db, $employeeId)
            ?? $db->one('SELECT * FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [$employeeId, $today]);
    }

    /** Opening and closing report of one outlet and business date. */
    public static function storeReports(Db $db, string $date, int $outletId): array
    {
        $out = ['opening' => null, 'closing' => null];
        foreach ($db->all('SELECT id, kind, status, submitted_by_name, submitted_at, created_by_name FROM hr_store_reports WHERE outlet_id = ? AND business_date = ?', [$outletId, $date]) as $r) {
            $out[(string) $r['kind']] = [
                'id' => (int) $r['id'], 'status' => (string) $r['status'],
                'submitted_by_name' => $r['submitted_by_name'], 'submitted_at' => $r['submitted_at'], 'created_by_name' => $r['created_by_name'],
            ];
        }

        return $out;
    }

    /** Is this report sent, or is there simply nothing to report today? */
    public static function reportDone(Db $db, string $kind, int $outletId, string $date, ?array $report = null): bool
    {
        $report ??= self::storeReports($db, $date, $outletId)[$kind];

        return ($report['status'] ?? null) === 'submitted' || ($report === null && TaskSchedule::due($db, $kind, $outletId, $date) === []);
    }

    // ------------------------------------------------------------------ closing hour

    /** @return array{allowed: bool, opens_at: ?string, opens_clock: ?string, message: ?string} */
    public static function closing(Db $db, array $e, array $attendance, ?string $nowUtc = null): array
    {
        $outletId = (int) $attendance['outlet_id'];
        $opens = Outlet::closingOpensAt($outletId, (string) $attendance['work_date'], (bool) $attendance['closing_duty'], $attendance['sched_end']);
        if ($opens === null || ($nowUtc ?? Support::nowUtc()) >= $opens
            || Overrides::has($db, (int) $e['id'], (string) $attendance['work_date'], 'closing_early')) {
            return ['allowed' => true, 'opens_at' => $opens, 'opens_clock' => $opens !== null ? Outlet::clock($opens, $outletId) : null, 'message' => null];
        }
        $clock = Outlet::clock($opens, $outletId);

        return ['allowed' => false, 'opens_at' => $opens, 'opens_clock' => $clock, 'message' => 'Belum waktunya tutup toko. Proses tutup toko baru bisa dimulai pukul ' . $clock . '.'];
    }

    // ------------------------------------------------------------------ blockers (one reason per missing step)

    /** Why this employee cannot open the cashier now (same rule as OpsGate in POS). @return list<array{code: string, message: string}> */
    public static function cashierBlockers(array $e, ?array $attendance): array
    {
        if (!(bool) $e['attendance_required'] || $e['status'] !== 'active' || ($attendance !== null && $attendance['status'] === 'open')) {
            return [];
        }

        return [['code' => 'attendance_required', 'message' => 'Lakukan absen masuk terlebih dahulu.']];
    }

    /** Why this employee cannot fill in the opening report now. @return list<array{code: string, message: string}> */
    public static function openingReportBlockers(Db $db, array $e, array $attendance, PosLink $pos): array
    {
        if (!(bool) $e['uses_cashier'] || !$pos->available()
            || $pos->storeOpened((int) $attendance['outlet_id'], (string) $attendance['work_date']) !== null
            || Overrides::has($db, (int) $e['id'], (string) $attendance['work_date'], 'report_without_cashier')) {
            return [];
        }

        return [['code' => 'cashier_not_opened', 'message' => 'Buka kasir dulu di aplikasi Kasir, lalu isi laporan buka toko.']];
    }

    /** Why this employee cannot fill in the closing report now. @return list<array{code: string, message: string}> */
    public static function closingReportBlockers(Db $db, array $e, array $attendance, PosLink $pos): array
    {
        $closing = self::closing($db, $e, $attendance);
        if (!$closing['allowed']) {
            return [['code' => 'closing_not_open', 'message' => (string) $closing['message']]];
        }
        $open = $pos->openIn((int) $attendance['outlet_id']);

        return $open === [] ? [] : [['code' => 'cashier_open', 'message' => 'Tutup kasir dulu di aplikasi Kasir (masih terbuka: ' . implode(', ', $open) . ').']];
    }

    /** Why this employee cannot clock out now. @return list<array{code: string, message: string}> */
    public static function clockOutBlockers(Db $db, array $e, array $attendance, ?PosLink $pos = null): array
    {
        $date = (string) $attendance['work_date'];
        $outletId = (int) $attendance['outlet_id'];
        if (Overrides::has($db, (int) $e['id'], $date, 'clock_out')) {
            return [];
        }
        $closing = self::closing($db, $e, $attendance);
        if (!$closing['allowed']) {
            return [['code' => 'closing_not_open', 'message' => (string) $closing['message']]];
        }
        $pos ??= new PosLink($db);
        $out = [];
        if ($pos->openShift((int) $e['user_id']) !== null) {
            $out[] = ['code' => 'cashier_open', 'message' => 'Kasir Anda masih terbuka. Tutup kasir dulu di aplikasi Kasir.'];
        }
        $reports = self::storeReports($db, $date, $outletId);
        if (self::openingReportBlockers($db, $e, $attendance, $pos) !== []) {
            $out[] = ['code' => 'cashier_not_opened', 'message' => 'Kasir hari ini belum dibuka, jadi buka toko belum selesai. Buka kasir dulu, atau minta izin khusus Admin.'];
        }
        if ((bool) $attendance['opening_duty'] && !self::reportDone($db, 'opening', $outletId, $date, $reports['opening'])) {
            $out[] = ['code' => 'opening_report_missing', 'message' => 'Laporan buka toko belum dikirim.'];
        }
        if ((bool) $attendance['closing_duty']) {
            $stock = self::stockBlocker($db, $e, $date, $outletId);
            if ($stock !== null) {
                $out[] = $stock;
            }
            if (!self::reportDone($db, 'closing', $outletId, $date, $reports['closing'])) {
                $out[] = ['code' => 'closing_report_missing', 'message' => 'Laporan tutup toko belum dikirim.'];
            }
        }

        return $out;
    }

    /** @return array{code: string, message: string}|null */
    private static function stockBlocker(Db $db, array $e, string $date, int $outletId): ?array
    {
        if (!StockLink::hasAccess($db, (int) $e['user_id']) || StockLink::due($db, $date, $outletId) === 0) {
            return null;
        }
        $st = StockLink::report($db, $date, $outletId)['status'] ?? null;
        if ($st === 'rejected') {
            return ['code' => 'stock_report_rejected', 'message' => 'Admin meminta stok dihitung ulang. Perbaiki lalu kirim lagi di Stock Input.'];
        }

        return in_array($st, ['submitted', 'approved'], true) ? null
            : ['code' => 'stock_report_missing', 'message' => 'Hitung stok hari ini belum dikirim. Buka Stock Input.'];
    }

    // ------------------------------------------------------------------ the whole picture

    /**
     * State for the employee's "Hari ini" screen ($date null) and for the Admin (any date, nothing hidden).
     *
     * @param array<string, int|bool|string|null> $settings
     */
    public static function build(Db $db, array $e, array $settings, ?PosLink $pos = null, ?string $date = null): array
    {
        $att = $date === null ? self::openAttendance($db, (int) $e['id'])
            : $db->one('SELECT * FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [(int) $e['id'], $date]);
        $outletId = (int) ($att['outlet_id'] ?? ($date === null ? Outlet::current()['id'] : $e['outlet_id']));

        return Outlet::within($outletId, static fn (): array => self::state($db, $e, $settings, $pos ?? new PosLink($db), $date, $att, $outletId));
    }

    private static function state(Db $db, array $e, array $settings, PosLink $pos, ?string $date, ?array $att, int $outletId): array
    {
        $staff = $date === null;
        $today = $date ?? Support::today();
        if ($staff && $att === null) {
            $att = self::currentAttendance($db, (int) $e['id'], $today);
            $outletId = (int) ($att['outlet_id'] ?? $outletId);
        }
        $window = $staff && $att === null ? Attendance::window($db, $e, $settings) : null;
        $workDate = (string) ($att['work_date'] ?? $window['work_date'] ?? $today);
        $schedule = Schedule::one($db, (int) $e['id'], $workDate);
        $open = $att !== null && $att['status'] === 'open';
        $closed = $att !== null && $att['status'] === 'closed';
        $openingDuty = $att !== null ? (bool) $att['opening_duty'] : (!$schedule['scheduled'] || $schedule['opening_duty']);
        $closingDuty = $att !== null ? (bool) $att['closing_duty'] : (!$schedule['scheduled'] || $schedule['closing_duty']);
        $usesCashier = (bool) $e['uses_cashier'] && $pos->available();
        $reports = self::storeReports($db, $workDate, $outletId);
        $openingDone = self::reportDone($db, 'opening', $outletId, $workDate, $reports['opening']);
        $closing = $open ? self::closing($db, $e, $att) : ['allowed' => $closed, 'opens_at' => null, 'opens_clock' => null, 'message' => null];

        $openShift = $usesCashier ? $pos->openShift((int) $e['user_id']) : null;
        if (!$staff && $openShift !== null && $openShift['business_date'] !== $workDate) {
            $openShift = null; // the Admin looks at another day
        }
        $lastShift = $usesCashier && $att !== null ? $pos->lastShift((int) $e['user_id'], $outletId, $workDate) : null;
        $shift = $openShift ?? $lastShift;
        $store = $usesCashier && $att !== null && $shift === null ? $pos->storeOpened($outletId, $workDate) : null;

        // ---- buka toko
        $opening = [['key' => 'clock_in', 'label' => 'Absen Masuk', 'done' => $att !== null,
            'detail' => $att !== null ? ['at' => $att['clock_in_at'], 'status_in' => $att['status_in'], 'late_minutes' => (int) $att['late_minutes']] : null]];
        if ($usesCashier) {
            $opening[] = ['key' => 'open_cashier', 'label' => 'Buka Kasir', 'done' => $shift !== null || $store !== null || ($att !== null && Overrides::has($db, (int) $e['id'], $workDate, 'report_without_cashier')),
                'detail' => $shift !== null ? ['number' => $shift['number'], 'at' => $shift['opened_at']] : ($store !== null ? ['by' => $store['cashier_name'], 'at' => $store['opened_at']] : null)];
        }
        if ($openingDuty) {
            $opening[] = ['key' => 'opening_report', 'label' => 'Laporan Buka Toko', 'done' => $openingDone, 'doing' => ($reports['opening']['status'] ?? null) === 'draft',
                'detail' => $reports['opening'], 'nothing_to_do' => $openingDone && $reports['opening'] === null,
                'blockers' => $open && !$openingDone ? self::openingReportBlockers($db, $e, $att, $pos) : []];
        }
        $opening = self::number('opening', $opening, $closed);
        $opened = self::phaseDone($opening);

        // ---- tutup toko
        $steps = [];
        if ($usesCashier && ($shift !== null || !$closed)) {
            $steps[] = ['key' => 'close_cashier', 'label' => 'Tutup Kasir', 'done' => $openShift === null && ($closed || ($opened && $closing['allowed'])),
                'detail' => $openShift === null && $lastShift !== null ? ['number' => $lastShift['number'], 'at' => $lastShift['closed_at']] : null];
        }
        if ($closingDuty) {
            $due = StockLink::hasAccess($db, (int) $e['user_id']) ? StockLink::due($db, $workDate, $outletId) : 0;
            $stock = $due > 0 ? StockLink::report($db, $workDate, $outletId) : null;
            $stockDone = $due === 0 || in_array($stock['status'] ?? null, ['submitted', 'approved'], true);
            $reportDone = self::reportDone($db, 'closing', $outletId, $workDate, $reports['closing']);
            $steps[] = ['key' => 'closing_report', 'label' => 'Laporan Tutup Toko', 'done' => $reportDone && $stockDone, 'doing' => ($reports['closing']['status'] ?? null) === 'draft',
                'detail' => $reports['closing'], 'report_done' => $reportDone, 'blockers' => $open && !$reportDone ? self::closingReportBlockers($db, $e, $att, $pos) : [], 'nothing_to_do' => $reportDone && $reports['closing'] === null,
                'stock' => $due > 0 ? ['done' => $stockDone, 'items_due' => $due, 'status' => $stock['status'] ?? null, 'review_note' => $stock['review_note'] ?? null] : null];
        }
        $steps[] = ['key' => 'clock_out', 'label' => 'Absen Pulang', 'done' => $closed,
            'detail' => $closed ? ['at' => $att['clock_out_at'], 'worked_minutes' => (int) $att['worked_minutes'], 'overtime_minutes' => (int) $att['overtime_minutes'], 'by_admin' => $att['clock_out_source'] === 'admin'] : null];
        $closingSteps = self::number('closing', $steps, $closed, $opened && $closing['allowed']);

        $cashierBlockers = $usesCashier ? self::cashierBlockers($e, $att) : [];
        $clockOutBlockers = $open ? self::clockOutBlockers($db, $e, $att, $pos) : [];
        $complete = $closed && self::phaseDone(array_slice($closingSteps, 0, -1)) && $opened;
        $hide = $staff && !$closing['allowed'];

        return [
            'work_date' => $workDate,
            'outlet' => ['id' => $outletId, 'name' => Outlet::name($outletId)],
            'schedule' => $schedule,
            'duties' => ['opening' => $openingDuty, 'closing' => $closingDuty],
            'uses_cashier' => $usesCashier,
            'attendance' => $att !== null ? Attendance::row($att) : null,
            'phase' => $att === null || ($open && !$opened) ? 'opening' : ($closed ? 'finished' : ($closing['allowed'] ? 'closing' : 'running')),
            'opening' => $opening,
            // Before the closing hour: only the allowed time, nothing about the closing itself.
            'closing' => ['allowed' => $closing['allowed'], 'opens_at' => $closing['opens_at'], 'opens_clock' => $closing['opens_clock'], 'message' => $closing['message'], 'steps' => $hide ? null : $closingSteps],
            'shift' => $hide ? ($shift !== null ? ['number' => $shift['number'], 'status' => $shift['status'], 'opened_at' => $shift['opened_at']] : null) : $shift,
            'complete' => $complete,
            'status' => self::status($att, $opened, $opening, $closing['allowed'], $closingSteps, $openShift, $complete),
            'can' => [
                'clock_in' => $att === null && $e['status'] === 'active' && ($window['ok'] ?? true),
                'open_cashier' => $usesCashier && $open && $openShift === null && $cashierBlockers === [],
                'clock_out' => $open && $clockOutBlockers === [],
            ],
            'clock_in_window' => $window,
            'blockers' => ['open_cashier' => $cashierBlockers, 'clock_out' => $hide ? [] : $clockOutBlockers],
        ];
    }

    /** Gives every step its number and state: the first unfinished one is current, the rest wait for it. */
    private static function number(string $phase, array $steps, bool $finished, bool $started = true): array
    {
        $total = count($steps);
        $waiting = !$started;
        foreach ($steps as $i => $s) {
            $state = $s['done'] ? 'done' : ($finished ? 'skipped' : ($waiting ? 'blocked' : 'current'));
            $waiting = $waiting || !$s['done'];
            $steps[$i] = ['phase' => $phase, 'no' => $i + 1, 'total' => $total, 'state' => $state] + $s + ['doing' => false];
        }

        return $steps;
    }

    /** @param list<array<string, mixed>> $steps */
    private static function phaseDone(array $steps): bool
    {
        return array_filter($steps, static fn (array $s): bool => !$s['done']) === [];
    }

    /** Compact state for override before/after records. */
    public static function summary(Db $db, array $e, string $date): array
    {
        $att = $db->one('SELECT outlet_id, status, clock_in_at, clock_out_at FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [(int) $e['id'], $date]);
        $outletId = (int) ($att['outlet_id'] ?? Outlet::current()['id']);
        $reports = self::storeReports($db, $date, $outletId);

        return [
            'attendance' => $att['status'] ?? 'none',
            'clock_in_at' => $att['clock_in_at'] ?? null,
            'clock_out_at' => $att['clock_out_at'] ?? null,
            'opening_report' => $reports['opening']['status'] ?? 'none',
            'closing_report' => $reports['closing']['status'] ?? 'none',
            'stock_report' => StockLink::report($db, $date, $outletId)['status'] ?? 'none',
            'cashier_open' => (new PosLink($db))->openShift((int) $e['user_id']) !== null,
        ];
    }

    /** One line for the Admin dashboard and the top of the employee's screen. */
    private static function status(?array $att, bool $opened, array $opening, bool $closingAllowed, array $closing, ?array $openShift, bool $complete): array
    {
        $s = static fn (string $code, string $label, string $tone): array => ['code' => $code, 'label' => $label, 'tone' => $tone];
        if ($att === null) {
            return $s('not_clocked_in', 'Belum absen masuk', 'neutral');
        }
        if ($att['status'] === 'closed') {
            return $complete ? $s('finished', 'Selesai', 'success') : $s('finished_incomplete', 'Pulang, tugas belum lengkap', 'warning');
        }
        $current = static function (array $steps): ?array {
            foreach ($steps as $x) {
                if ($x['state'] === 'current') {
                    return $x;
                }
            }

            return null;
        };
        if (!$opened) {
            $c = $current($opening);

            return $s('opening', 'Buka toko · langkah ' . ($c['no'] ?? 1) . ' dari ' . count($opening), 'warning');
        }
        if (!$closingAllowed) {
            return $openShift !== null ? $s('running', 'Kasir berjalan', 'info') : $s('running', 'Sedang bertugas', 'info');
        }
        $c = $current($closing);

        return $s('closing', 'Tutup toko · langkah ' . ($c['no'] ?? 1) . ' dari ' . count($closing), 'warning');
    }
}
