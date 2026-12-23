<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Input;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/**
 * Admin overrides for special situations (system down, emergency, a colleague takes over).
 * Every override stores who, when, why, and the state before/after — and is never deleted.
 *
 * Permission overrides (granted for one employee and one work date):
 *   new_session          — may clock in although an earlier session is still open
 *   report_without_cashier — may fill in the opening report although no cashier was opened
 *   closing_early        — may start closing before the outlet's closing hour
 *   clock_out            — may clock out although the steps before it are not finished
 *   report_incomplete    — may submit a store report with missing items or photos
 *   attendance_exception — may clock in/out outside the store area or outside working hours (GPS trouble, errand)
 * Action overrides (recorded by Attendance): manual_clock_in, force_clock_out, attendance_edit.
 */
final class Overrides
{
    public const GRANTS = [
        'attendance_exception' => 'Boleh absen di luar lokasi atau di luar jam kerja',
        'new_session' => 'Boleh absen masuk walau sesi sebelumnya belum ditutup',
        'report_without_cashier' => 'Boleh isi laporan buka toko tanpa buka kasir',
        'report_incomplete' => 'Boleh kirim laporan yang belum lengkap',
        'closing_early' => 'Boleh mulai tutup toko sebelum jamnya',
        'clock_out' => 'Boleh absen pulang walau tugas belum selesai',
    ];
    public const LABELS = self::GRANTS + [
        'cashier_without_opening' => 'Boleh buka kasir tanpa laporan buka toko',
        'manual_clock_in' => 'Absen masuk oleh Admin',
        'force_clock_out' => 'Absen pulang oleh Admin',
        'attendance_edit' => 'Koreksi jam absensi',
    ];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    public static function has(Db $db, int $employeeId, string $workDate, string $type): bool
    {
        try {
            return (int) $db->scalar('SELECT COUNT(*) FROM hr_overrides WHERE employee_id = ? AND work_date = ? AND override_type = ?', [$employeeId, $workDate, $type]) > 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /** Grants a permission override for one employee and one work date (default: today). */
    public function grant(array $data): array
    {
        $this->actor->require('override', 'Hanya Owner/Admin yang dapat memberi izin khusus.');
        $in = new Input($data);
        $employeeId = $in->int('employee_id', true, 1, 2147483647, 'Karyawan');
        $type = $in->enum('type', array_keys(self::GRANTS), null, 'Jenis izin');
        $reason = $in->str('reason', 500, true, 'Alasan');
        $date = $in->date('work_date', false, 'Tanggal') ?? Support::today();
        $in->done();
        Outlet::id();
        $e = (new Employees($this->db, $this->actor, $this->audit))->find((int) $employeeId);
        $before = Flow::summary($this->db, $e, $date);
        $id = $this->record($employeeId, $date, (string) $type, (string) $reason, $before, ['granted' => self::GRANTS[$type]]);

        return $this->row($this->db->one('SELECT o.*, e.full_name FROM hr_overrides o JOIN hr_employees e ON e.id = o.employee_id WHERE o.id = ?', [$id]) ?? []);
    }

    /** Low-level writer, also used by Attendance for its action overrides (inside its transaction). */
    public function record(int $employeeId, string $date, string $type, string $reason, mixed $before, mixed $after): int
    {
        $id = $this->db->insert(
            'INSERT INTO hr_overrides (employee_id, work_date, override_type, reason, before_state, after_state, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$employeeId, $date, $type, $reason, json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($after, JSON_UNESCAPED_UNICODE), $this->actor->userId, $this->actor->name]
        );
        $name = (string) $this->db->scalar('SELECT full_name FROM hr_employees WHERE id = ?', [$employeeId]);
        $this->audit->record('override.' . $type, 'employee', $employeeId, $name, ['date' => $date, 'reason' => $reason, 'before' => $before, 'after' => $after, 'override_id' => $id]);

        return $id;
    }

    public function list(?int $employeeId, ?string $from, ?string $to, int $limit, int $offset, int $page): array
    {
        $this->actor->require('hr.view', 'Anda tidak memiliki izin melihat data ini.');
        $where = [Employees::scope('e')];
        $params = [];
        if ($employeeId !== null) {
            $where[] = 'o.employee_id = ?';
            $params[] = $employeeId;
        }
        if ($from !== null && $to !== null) {
            $where[] = 'o.work_date BETWEEN ? AND ?';
            array_push($params, $from, $to);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM hr_overrides o JOIN hr_employees e ON e.id = o.employee_id $sql", $params);
        $rows = $this->db->all("SELECT o.*, e.full_name FROM hr_overrides o JOIN hr_employees e ON e.id = o.employee_id $sql ORDER BY o.id DESC LIMIT $limit OFFSET $offset", $params);

        return ['items' => array_map(fn (array $r): array => $this->row($r), $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    public function row(array $r): array
    {
        return [
            'id' => (int) ($r['id'] ?? 0),
            'employee_id' => (int) ($r['employee_id'] ?? 0),
            'employee_name' => $r['full_name'] ?? null,
            'work_date' => $r['work_date'] ?? null,
            'type' => $r['override_type'] ?? null,
            'type_label' => self::LABELS[$r['override_type'] ?? ''] ?? ($r['override_type'] ?? null),
            'reason' => $r['reason'] ?? null,
            'before' => isset($r['before_state']) ? json_decode((string) $r['before_state'], true) : null,
            'after' => isset($r['after_state']) ? json_decode((string) $r['after_state'], true) : null,
            'created_by_name' => $r['created_by_name'] ?? null,
            'created_at' => $r['created_at'] ?? null,
        ];
    }
}
