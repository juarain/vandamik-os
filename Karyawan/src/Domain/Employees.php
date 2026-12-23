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
 * Employee records. The login account (name, email, role, app access) lives in the Portal:
 * an employee here is always linked to one Portal user, and their name/email are copied
 * from the Portal so lists and reports stay readable.
 *
 * An employee belongs to one home outlet (payroll, dashboard) and may also work in other outlets they were given in
 * the Portal. Deleting keeps the row as a tombstone: name, attendance, sales, reports and pay stay readable.
 */
final class Employees
{
    public const PAY_TYPES = ['none' => 'Belum diatur', 'monthly' => 'Bulanan', 'daily' => 'Harian', 'hourly' => 'Per jam'];
    private const PAY_FIELDS = ['pay_type', 'pay_amount', 'pay_period', 'period_start_day', 'overtime_enabled', 'overtime_rate',
        'overtime_after_minutes', 'late_deduction_mode', 'late_deduction_amount', 'absence_deduction_amount'];
    private const ABSENCE_KINDS = ['permit' => 'Izin', 'sick' => 'Sakit', 'leave' => 'Cuti', 'other' => 'Lainnya'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    // ------------------------------------------------------------------ lookups

    public static function byUser(Db $db, int $userId): ?array
    {
        return $db->one('SELECT * FROM hr_employees WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
    }

    /** Condition: employees of the chosen outlet(s) — their home, or a place they may work. */
    public static function scope(string $t = 'hr_employees'): string
    {
        return '(' . Outlet::sql("$t.outlet_id") . " OR EXISTS (SELECT 1 FROM user_outlets uo WHERE uo.user_id = $t.user_id AND " . Outlet::sql('uo.outlet_id') . '))';
    }

    /** Is this employee in any outlet this user looks after, whichever outlet is chosen now? */
    public static function inReach(Db $db, int $id): bool
    {
        $e = $db->one('SELECT outlet_id, user_id FROM hr_employees WHERE id = ?', [$id]);
        if ($e === null) {
            return false;
        }
        foreach (array_merge([$e], $db->all('SELECT outlet_id FROM user_outlets WHERE user_id = ?', [(int) $e['user_id']])) as $x) {
            if (Outlet::permits($x['outlet_id'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Portal accounts that manage the app (Owner/Admin). They are never employees here: no attendance,
     * no reports, no payroll. @return array<int, true> user id => true
     */
    public static function managers(Db $db): array
    {
        try {
            $rows = $db->all("SELECT u.id FROM app_users u JOIN roles r ON r.id = u.role_id WHERE r.role_key IN ('owner', 'admin')");
        } catch (\PDOException) {
            return [];
        }

        return array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $rows), true);
    }

    /** @param list<array<string, mixed>> $employees @return list<array<string, mixed>> without Owner/Admin accounts */
    public static function withoutManagers(Db $db, array $employees): array
    {
        $managers = self::managers($db);

        return array_values(array_filter($employees, static fn (array $e): bool => !isset($managers[(int) $e['user_id']])));
    }

    public function find(int $id): array
    {
        $e = $this->db->one('SELECT * FROM hr_employees WHERE id = ? AND deleted_at IS NULL', [$id]);
        if ($e === null || ((int) $e['user_id'] !== $this->actor->userId && !self::inReach($this->db, $id))) {
            throw ApiException::notFound('Karyawan tidak ditemukan.');
        }

        return $e;
    }

    /** Staff accounts of the Portal that can be linked (active or invited). Owner/Admin accounts are managers, not employees. */
    public function portalUsers(): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mengelola karyawan.');
        try {
            $rows = $this->db->all(
                "SELECT u.id, u.full_name, u.email, u.job_title, u.status, r.role_key, r.name AS role_name, e.id AS employee_id
                 FROM app_users u JOIN roles r ON r.id = u.role_id
                 LEFT JOIN hr_employees e ON e.user_id = u.id
                 WHERE u.status <> 'inactive' AND u.deleted_at IS NULL AND r.role_key NOT IN ('owner', 'admin')
                   AND EXISTS (SELECT 1 FROM user_outlets uo WHERE uo.user_id = u.id AND " . Outlet::sql('uo.outlet_id') . ")
                 ORDER BY u.full_name"
            );
        } catch (\PDOException) {
            throw ApiException::unavailable('Data akun Portal belum dapat dibaca.', 'portal_tables_missing');
        }

        return ['items' => array_map(static fn (array $u): array => [
            'id' => (int) $u['id'], 'full_name' => $u['full_name'], 'email' => $u['email'], 'job_title' => $u['job_title'],
            'status' => $u['status'], 'role' => ['key' => $u['role_key'], 'name' => $u['role_name']],
            'employee_id' => $u['employee_id'] !== null ? (int) $u['employee_id'] : null,
        ], $rows)];
    }

    public function list(?string $status, ?string $search): array
    {
        $this->actor->require('hr.view', 'Anda tidak memiliki izin melihat data karyawan.');
        $this->syncFromPortal();
        $where = ['deleted_at IS NULL', self::scope()];
        $params = [];
        if ($status === 'active' || $status === 'inactive') {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if ($search !== null && $search !== '') {
            $where[] = '(full_name LIKE ? OR position LIKE ? OR email LIKE ?)';
            $like = Support::like($search);
            array_push($params, $like, $like, $like);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $rows = $this->db->all("SELECT * FROM hr_employees $sql ORDER BY status = 'inactive', full_name", $params);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $today = Support::today();
        $sched = new Schedule($this->db, $ids, $today, $today);

        $managers = self::managers($this->db);

        return ['items' => array_map(fn (array $r): array => $this->row($r) + [
            'today' => $sched->forDate((int) $r['id'], $today),
            'is_manager' => isset($managers[(int) $r['user_id']]),
        ], $rows)];
    }

    public function get(int $id): array
    {
        $e = $this->find($id);
        if (!$this->actor->can('hr.view') && (int) $e['user_id'] !== $this->actor->userId) {
            throw ApiException::notFound('Karyawan tidak ditemukan.');
        }

        return $this->detail($e);
    }

    public function detail(array $e): array
    {
        $id = (int) $e['id'];
        $out = $this->row($e);
        $out['is_manager'] = isset(self::managers($this->db)[(int) $e['user_id']]);
        $out['schedule'] = array_map(static fn (array $s): array => [
            'weekday' => (int) $s['weekday'], 'day' => Schedule::DAYS[(int) $s['weekday']] ?? '',
            'start_time' => substr((string) $s['start_time'], 0, 5), 'end_time' => substr((string) $s['end_time'], 0, 5),
            'opening_duty' => (bool) $s['opening_duty'], 'closing_duty' => (bool) $s['closing_duty'],
        ], $this->db->all('SELECT * FROM hr_schedules WHERE employee_id = ? ORDER BY weekday', [$id]));
        $out['overrides'] = array_map(static fn (array $o): array => [
            'id' => (int) $o['id'], 'work_date' => $o['work_date'], 'is_off' => (bool) $o['is_off'],
            'start_time' => $o['start_time'] !== null ? substr((string) $o['start_time'], 0, 5) : null,
            'end_time' => $o['end_time'] !== null ? substr((string) $o['end_time'], 0, 5) : null,
            'opening_duty' => (bool) $o['opening_duty'], 'closing_duty' => (bool) $o['closing_duty'], 'note' => $o['note'],
        ], $this->db->all('SELECT * FROM hr_schedule_overrides WHERE employee_id = ? AND work_date >= ? ORDER BY work_date LIMIT 60', [$id, Support::today()]));
        $out['absences'] = array_map(static fn (array $a): array => [
            'id' => (int) $a['id'], 'work_date' => $a['work_date'], 'kind' => $a['kind'], 'kind_label' => self::ABSENCE_KINDS[$a['kind']] ?? $a['kind'],
            'paid' => (bool) $a['paid'], 'note' => $a['note'], 'created_by_name' => $a['created_by_name'],
        ], $this->db->all('SELECT * FROM hr_absences WHERE employee_id = ? ORDER BY work_date DESC LIMIT 60', [$id]));
        if ($this->canSeePay($e)) {
            $out['components'] = array_map(static fn (array $c): array => [
                'id' => (int) $c['id'], 'name' => $c['name'], 'kind' => $c['kind'], 'basis' => $c['basis'],
                'amount' => (string) $c['amount'], 'is_active' => (bool) $c['is_active'],
            ], $this->db->all('SELECT * FROM hr_pay_components WHERE employee_id = ? ORDER BY is_active DESC, kind, name', [$id]));
        }

        return $out;
    }

    public function row(array $e): array
    {
        $out = [
            'id' => (int) $e['id'],
            'user_id' => (int) $e['user_id'],
            'full_name' => $e['full_name'],
            'email' => $e['email'],
            'phone' => $e['phone'],
            'position' => $e['position'],
            'outlet_id' => (int) $e['outlet_id'],
            'outlet_name' => Outlet::name($e['outlet_id']),
            'photo' => $e['photo_id'] !== null ? 'photos/' . (int) $e['photo_id'] : null,
            'status' => $e['status'],
            'start_date' => $e['start_date'],
            'uses_cashier' => (bool) $e['uses_cashier'],
            'attendance_required' => (bool) $e['attendance_required'],
            'late_tolerance_minutes' => $e['late_tolerance_minutes'] !== null ? (int) $e['late_tolerance_minutes'] : null,
            'notes' => $this->actor->can('hr.view') ? $e['notes'] : null,
        ];
        if ($this->canSeePay($e)) {
            $out['pay'] = [
                'pay_type' => $e['pay_type'],
                'pay_type_label' => self::PAY_TYPES[$e['pay_type']] ?? $e['pay_type'],
                'pay_amount' => (string) $e['pay_amount'],
                'pay_period' => $e['pay_period'],
                'period_start_day' => (int) $e['period_start_day'],
                'overtime_enabled' => (bool) $e['overtime_enabled'],
                'overtime_rate' => (string) $e['overtime_rate'],
                'overtime_after_minutes' => (int) $e['overtime_after_minutes'],
                'late_deduction_mode' => $e['late_deduction_mode'],
                'late_deduction_amount' => (string) $e['late_deduction_amount'],
                'absence_deduction_amount' => (string) $e['absence_deduction_amount'],
            ];
        }

        return $out;
    }

    private function canSeePay(array $e): bool
    {
        return $this->actor->can('payroll.manage') || (int) $e['user_id'] === $this->actor->userId;
    }

    /** Keeps names/emails in step with the Portal (renames there show up here). */
    public function syncFromPortal(): void
    {
        try {
            $this->db->run(
                'UPDATE hr_employees e JOIN app_users u ON u.id = e.user_id
                 SET e.full_name = u.full_name, e.email = u.email
                 WHERE e.deleted_at IS NULL AND (e.full_name <> u.full_name OR e.email <> u.email)'
            );
        } catch (\PDOException) {
            // Portal tables unavailable: keep the copies.
        }
    }

    // ------------------------------------------------------------------ create / update

    public function create(array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin menambah karyawan.');
        $in = new Input($data);
        $userId = $in->int('user_id', true, 1, 2147483647, 'Akun Portal');
        $in->done();
        try {
            $u = $this->db->one('SELECT id, full_name, email, status FROM app_users WHERE id = ? AND deleted_at IS NULL', [$userId]);
        } catch (\PDOException) {
            $u = null;
        }
        if ($u === null || $u['status'] === 'inactive') {
            throw ApiException::validation(['user_id' => 'Akun Portal tidak ditemukan atau sudah dinonaktifkan.']);
        }
        if (isset(self::managers($this->db)[(int) $u['id']])) {
            throw ApiException::validation(['user_id' => 'Akun Owner/Admin hanya untuk mengatur aplikasi, tidak bisa didaftarkan sebagai karyawan.']);
        }
        $outletId = Outlet::id();
        $places = array_map(static fn (array $x): int => (int) $x['outlet_id'], $this->db->all('SELECT outlet_id FROM user_outlets WHERE user_id = ?', [(int) $u['id']]));
        if (!in_array($outletId, $places, true)) {
            throw ApiException::validation(['user_id' => 'Akun ini belum ditempatkan di cabang ' . Outlet::name($outletId) . '. Atur dulu di Portal › Pengguna.']);
        }
        $fields = $this->fields($data, true) + ['outlet_id' => $outletId];

        try {
            $id = $this->db->transaction(function () use ($u, $fields): int {
                $cols = array_keys($fields);
                $id = $this->db->insert(
                    'INSERT INTO hr_employees (user_id, full_name, email, created_by' . ($cols ? ', ' . implode(', ', $cols) : '') . ')
                     VALUES (?, ?, ?, ?' . str_repeat(', ?', count($cols)) . ')',
                    array_merge([(int) $u['id'], (string) $u['full_name'], (string) $u['email'], $this->actor->userId], array_map(static fn ($v) => is_bool($v) ? (int) $v : $v, array_values($fields)))
                );
                $this->audit->record('employee.created', 'employee', $id, (string) $u['full_name'], ['fields' => $this->auditable($fields)]);

                return $id;
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                throw ApiException::conflict('Akun ini sudah terdaftar sebagai karyawan.', 'already_employee');
            }
            throw $e;
        }

        return $this->detail($this->find($id));
    }

    public function update(int $id, array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mengubah data karyawan.');
        $e = $this->find($id);
        $fields = $this->fields($data, false);
        $changes = [];
        foreach ($fields as $k => $v) {
            $old = $e[$k];
            $same = is_bool($v) ? (bool) $old === $v : (string) $old === (string) ($v ?? '');
            if (!$same || ($old === null) !== ($v === null)) {
                $changes[$k] = ['from' => $old, 'to' => $v];
            }
        }
        if ($changes === []) {
            return $this->detail($e);
        }
        $this->db->transaction(function () use ($id, $e, $changes): void {
            $sets = implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($changes)));
            $this->db->run("UPDATE hr_employees SET $sets WHERE id = ?", array_merge(array_map(static fn (array $c) => is_bool($c['to']) ? (int) $c['to'] : $c['to'], array_values($changes)), [$id]));
            $pay = array_intersect_key($changes, array_flip(self::PAY_FIELDS));
            $other = array_diff_key($changes, $pay);
            if ($other !== []) {
                $this->audit->record(isset($other['status']) ? 'employee.status_changed' : 'employee.updated', 'employee', $id, (string) $e['full_name'], ['changes' => $other]);
            }
            if ($pay !== []) {
                $this->audit->record('employee.pay_changed', 'employee', $id, (string) $e['full_name'], ['changes' => $pay]);
            }
        });

        return $this->detail($this->find($id));
    }

    // ------------------------------------------------------------------ delete

    /** What is attached to this employee, and is there anything that has to be finished first? */
    public function deleteCheck(int $id): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin menghapus karyawan.');
        $e = $this->find($id);
        $uid = (int) $e['user_id'];
        $count = function (string $sql, int $param): int {
            try {
                return (int) $this->db->scalar($sql, [$param]);
            } catch (\PDOException) {
                return 0; // that app is not installed
            }
        };
        $blockers = [];
        if (Flow::openAttendance($this->db, $id) !== null) {
            $blockers[] = 'Karyawan ini masih absen masuk. Tutup absensinya dulu.';
        }
        if ($count("SELECT COUNT(*) FROM pos_shifts WHERE open_cashier_id = ? AND status = 'open'", $uid) > 0) {
            $blockers[] = 'Kasir karyawan ini masih terbuka. Tutup kasirnya dulu.';
        }
        if (isset(self::managers($this->db)[$uid])) {
            $blockers[] = 'Akun Owner/Admin dihapus lewat Portal › Pengguna.';
        }
        if ($uid === $this->actor->userId) {
            $blockers[] = 'Anda tidak bisa menghapus akun sendiri.';
        }
        $unpaid = (string) $this->db->scalar(
            "SELECT COALESCE(SUM(p.net - p.paid_amount), 0) FROM hr_payslips p JOIN hr_payroll_runs r ON r.id = p.run_id WHERE p.employee_id = ? AND r.status = 'final' AND p.net > p.paid_amount", [$id]);

        return [
            'employee' => ['id' => $id, 'full_name' => $e['full_name'], 'email' => $e['email'], 'position' => $e['position'], 'outlet_name' => Outlet::name($e['outlet_id'])],
            'kept' => [
                ['label' => 'Absensi', 'count' => $count('SELECT COUNT(*) FROM hr_attendance WHERE employee_id = ?', $id)],
                ['label' => 'Laporan buka/tutup toko', 'count' => $count('SELECT COUNT(*) FROM hr_store_reports WHERE submitted_by = ?', $uid)],
                ['label' => 'Shift kasir', 'count' => $count('SELECT COUNT(*) FROM pos_shifts WHERE cashier_id = ?', $uid)],
                ['label' => 'Transaksi', 'count' => $count('SELECT COUNT(*) FROM pos_transactions WHERE cashier_id = ?', $uid)],
                ['label' => 'Laporan stok', 'count' => $count('SELECT COUNT(*) FROM stockin_reports WHERE created_by = ?', $uid)],
                ['label' => 'Slip gaji', 'count' => $count('SELECT COUNT(*) FROM hr_payslips WHERE employee_id = ?', $id)],
            ],
            'unpaid' => $unpaid,
            'blockers' => $blockers,
        ];
    }

    /**
     * Deletes the employee together with their Portal account. Both rows stay as tombstones, so every record that
     * points to them keeps its name; the person disappears from every list and can no longer sign in.
     */
    public function delete(int $id, array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin menghapus karyawan.');
        $in = new Input($data);
        $reason = $in->str('reason', 255, false, 'Alasan');
        $confirm = $in->str('confirm_name', 120, true, 'Nama karyawan');
        $in->done();
        $this->db->transaction(function () use ($id, $reason, $confirm): void {
            $this->db->one('SELECT id FROM hr_employees WHERE id = ? FOR UPDATE', [$id]);
            $check = $this->deleteCheck($id);
            $e = $this->find($id);
            if (mb_strtolower(trim((string) $confirm)) !== mb_strtolower(trim((string) $e['full_name']))) {
                throw ApiException::validation(['confirm_name' => 'Nama tidak sama. Ketik nama karyawan persis seperti yang tampil.']);
            }
            if ($check['blockers'] !== []) {
                throw new ApiException(409, 'delete_blocked', implode(' ', $check['blockers']), ['blockers' => $check['blockers']]);
            }
            $uid = (int) $e['user_id'];
            $this->db->run("UPDATE hr_employees SET status = 'inactive', deleted_at = UTC_TIMESTAMP(), deleted_by_name = ? WHERE id = ?", [$this->actor->name, $id]);
            foreach (['DELETE FROM user_module_permissions WHERE user_id = ?', 'DELETE FROM user_outlets WHERE user_id = ?',
                "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(), revoke_reason = 'deleted' WHERE user_id = ? AND revoked_at IS NULL",
                'UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL'] as $sql) {
                $this->db->run($sql, [$uid]);
            }
            $this->db->run(
                "UPDATE app_users SET status = 'inactive', email = ?, password_hash = NULL, avatar_url = NULL, deactivated_at = COALESCE(deactivated_at, UTC_TIMESTAMP()), deleted_at = UTC_TIMESTAMP() WHERE id = ?",
                ['dihapus-' . $uid . '@dihapus.invalid', $uid]
            );
            $this->audit->record('employee.deleted', 'employee', $id, (string) $e['full_name'], [
                'user_id' => $uid, 'email' => $e['email'], 'position' => $e['position'], 'outlet' => Outlet::name($e['outlet_id']), 'reason' => $reason,
                'kept' => array_column($check['kept'], 'count', 'label'), 'unpaid' => $check['unpaid'],
            ]);
        });

        return ['deleted' => true];
    }

    /** @return array<string, mixed> validated column => value (only keys present in $data) */
    private function fields(array $data, bool $creating): array
    {
        $in = new Input($data);
        $out = [];
        if (!$creating && array_key_exists('outlet_id', $data)) {
            $out['outlet_id'] = $in->int('outlet_id', true, 1, 2147483647, 'Cabang');
            if ($out['outlet_id'] !== null && !Outlet::permits($out['outlet_id'])) {
                throw ApiException::forbidden('Anda tidak memiliki akses ke cabang ini.', 'outlet_forbidden');
            }
        }
        $has = static fn (string $k): bool => array_key_exists($k, $data);
        $payTouched = array_intersect(array_keys($data), self::PAY_FIELDS) !== [];
        if ($payTouched && !$this->actor->can('payroll.manage')) {
            throw ApiException::forbidden('Anda tidak memiliki izin mengatur gaji.', 'permission_denied');
        }
        if ($has('phone')) {
            $phone = $in->str('phone', 32, false, 'Nomor HP');
            if ($phone !== null && preg_match('/^[0-9+() .-]{6,32}$/', $phone) !== 1) {
                $in->error('phone', 'Nomor HP hanya boleh berisi angka, spasi, +, -, (, ).');
            }
            $out['phone'] = $phone;
        }
        if ($has('position')) {
            $out['position'] = $in->str('position', 80, false, 'Jabatan');
        }
        if ($has('status')) {
            $out['status'] = $in->enum('status', ['active', 'inactive'], null, 'Status');
        }
        if ($has('start_date')) {
            $out['start_date'] = $in->date('start_date', false, 'Tanggal mulai bekerja');
        }
        if ($has('uses_cashier')) {
            $out['uses_cashier'] = $in->bool('uses_cashier');
        }
        if ($has('attendance_required')) {
            $out['attendance_required'] = $in->bool('attendance_required', true);
        }
        if ($has('late_tolerance_minutes')) {
            $out['late_tolerance_minutes'] = $data['late_tolerance_minutes'] === null || $data['late_tolerance_minutes'] === ''
                ? null : $in->int('late_tolerance_minutes', false, 0, 240, 'Toleransi terlambat');
        }
        if ($has('notes')) {
            $out['notes'] = $in->str('notes', 500, false, 'Catatan');
        }
        if ($has('pay_type')) {
            $out['pay_type'] = $in->enum('pay_type', array_keys(self::PAY_TYPES), null, 'Jenis gaji');
        }
        foreach (['pay_amount' => 'Nominal gaji', 'overtime_rate' => 'Upah lembur per jam', 'late_deduction_amount' => 'Potongan terlambat',
            'absence_deduction_amount' => 'Potongan tidak hadir'] as $k => $label) {
            if ($has($k)) {
                $out[$k] = $in->dec($k, 2, true, '0', false, '999999999999', $label);
            }
        }
        if ($has('pay_period')) {
            $out['pay_period'] = $in->enum('pay_period', ['monthly', 'weekly'], null, 'Periode gaji');
        }
        if ($has('period_start_day')) {
            $out['period_start_day'] = $in->int('period_start_day', true, 1, 28, 'Awal periode');
        }
        if ($has('overtime_enabled')) {
            $out['overtime_enabled'] = $in->bool('overtime_enabled');
        }
        if ($has('overtime_after_minutes')) {
            $out['overtime_after_minutes'] = $in->int('overtime_after_minutes', true, 0, 600, 'Batas lembur');
        }
        if ($has('late_deduction_mode')) {
            $out['late_deduction_mode'] = $in->enum('late_deduction_mode', ['none', 'per_minute', 'per_late'], null, 'Cara potongan terlambat');
        }
        $period = $out['pay_period'] ?? null;
        if ($period === 'weekly' && isset($out['period_start_day']) && $out['period_start_day'] > 7) {
            $in->error('period_start_day', 'Untuk gaji mingguan, pilih hari 1 (Senin) sampai 7 (Minggu).');
        }
        $in->done();

        return $out;
    }

    /** @return array<string, mixed> */
    private function auditable(array $fields): array
    {
        return array_map(static fn ($v) => is_bool($v) ? $v : $v, $fields);
    }

    // ------------------------------------------------------------------ schedule

    public function saveSchedule(int $id, array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mengatur jadwal.');
        $e = $this->find($id);
        $in = new Input($data);
        $days = $in->list('days', false, 7, 'Jadwal');
        $rows = [];
        foreach ($days as $i => $d) {
            if (!is_array($d)) {
                $in->error("days.$i", 'Format jadwal tidak valid.');
                continue;
            }
            $di = new Input($d);
            $weekday = $di->int('weekday', true, 1, 7, 'Hari');
            if ($weekday === null) {
                $in->error("days.$i.weekday", 'Hari tidak valid.');
            }
            $start = self::time($d['start_time'] ?? null);
            $end = self::time($d['end_time'] ?? null);
            if ($start === null) {
                $in->error("days.$i.start_time", 'Jam masuk tidak valid (format JJ:MM).');
            }
            if ($end === null) {
                $in->error("days.$i.end_time", 'Jam pulang tidak valid (format JJ:MM).');
            }
            if ($start !== null && $start === $end) {
                $in->error("days.$i.end_time", 'Jam pulang tidak boleh sama dengan jam masuk.');
            }
            if ($weekday !== null && isset($rows[$weekday])) {
                $in->error("days.$i.weekday", 'Hari ' . Schedule::DAYS[$weekday] . ' diisi dua kali.');
            }
            if ($weekday !== null && $start !== null && $end !== null) {
                $rows[$weekday] = [$weekday, $start, $end, $di->bool('opening_duty', true), $di->bool('closing_duty', true)];
            }
        }
        $in->done();
        $before = $this->detail($e)['schedule'];
        $this->db->transaction(function () use ($id, $rows, $e, $before): void {
            $this->db->run('DELETE FROM hr_schedules WHERE employee_id = ?', [$id]);
            ksort($rows);
            foreach ($rows as [$w, $s, $t, $o, $c]) {
                $this->db->run('INSERT INTO hr_schedules (employee_id, weekday, start_time, end_time, opening_duty, closing_duty) VALUES (?, ?, ?, ?, ?, ?)', [$id, $w, $s, $t, (int) $o, (int) $c]);
            }
            $this->audit->record('schedule.updated', 'employee', $id, (string) $e['full_name'], [
                'before' => array_map(static fn (array $x): string => $x['day'] . ' ' . $x['start_time'] . '-' . $x['end_time'], $before),
                'after' => array_map(static fn (array $x): string => Schedule::DAYS[$x[0]] . ' ' . substr($x[1], 0, 5) . '-' . substr($x[2], 0, 5), array_values($rows)),
            ]);
        });

        return $this->detail($this->find($id));
    }

    public function saveOverride(int $id, array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mengatur jadwal.');
        $e = $this->find($id);
        $in = new Input($data);
        $date = $in->date('work_date', true, 'Tanggal');
        $off = $in->bool('is_off');
        $note = $in->str('note', 255, false, 'Catatan');
        $start = $off ? null : self::time($data['start_time'] ?? null);
        $end = $off ? null : self::time($data['end_time'] ?? null);
        if (!$off && ($start === null || $end === null || $start === $end)) {
            $in->error('start_time', 'Isi jam masuk dan jam pulang (format JJ:MM), atau pilih libur.');
        }
        $open = $in->bool('opening_duty', true);
        $close = $in->bool('closing_duty', true);
        $in->done();
        $this->db->transaction(function () use ($id, $e, $date, $off, $start, $end, $open, $close, $note): void {
            $this->db->run(
                'INSERT INTO hr_schedule_overrides (employee_id, work_date, is_off, start_time, end_time, opening_duty, closing_duty, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE is_off = VALUES(is_off), start_time = VALUES(start_time), end_time = VALUES(end_time),
                   opening_duty = VALUES(opening_duty), closing_duty = VALUES(closing_duty), note = VALUES(note), created_by = VALUES(created_by)',
                [$id, $date, (int) $off, $start, $end, (int) $open, (int) $close, $note, $this->actor->userId]
            );
            $this->audit->record('schedule.override_saved', 'employee', $id, (string) $e['full_name'], [
                'date' => $date, 'off' => $off, 'start' => $start, 'end' => $end, 'opening_duty' => $open, 'closing_duty' => $close, 'note' => $note,
            ]);
        });

        return $this->detail($this->find($id));
    }

    public function deleteOverride(int $id, int $overrideId): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mengatur jadwal.');
        $e = $this->find($id);
        $o = $this->db->one('SELECT * FROM hr_schedule_overrides WHERE id = ? AND employee_id = ?', [$overrideId, $id]) ?? throw ApiException::notFound('Jadwal khusus tidak ditemukan.');
        $this->db->run('DELETE FROM hr_schedule_overrides WHERE id = ?', [$overrideId]);
        $this->audit->record('schedule.override_deleted', 'employee', $id, (string) $e['full_name'], ['date' => $o['work_date']]);

        return $this->detail($this->find($id));
    }

    // ------------------------------------------------------------------ absences (izin/sakit/cuti)

    public function saveAbsence(int $id, array $data): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mencatat izin/sakit.');
        $e = $this->find($id);
        $in = new Input($data);
        $date = $in->date('work_date', true, 'Tanggal');
        $kind = $in->enum('kind', array_keys(self::ABSENCE_KINDS), null, 'Jenis');
        $paid = $in->bool('paid');
        $note = $in->str('note', 255, false, 'Catatan');
        $in->done();
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [$id, $date]) > 0) {
            throw ApiException::conflict('Karyawan sudah absen masuk pada tanggal itu.', 'attendance_exists');
        }
        $this->db->transaction(function () use ($id, $e, $date, $kind, $paid, $note): void {
            $this->db->run(
                'INSERT INTO hr_absences (employee_id, work_date, kind, paid, note, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE kind = VALUES(kind), paid = VALUES(paid), note = VALUES(note), created_by = VALUES(created_by), created_by_name = VALUES(created_by_name)',
                [$id, $date, $kind, (int) $paid, $note, $this->actor->userId, $this->actor->name]
            );
            $this->audit->record('absence.saved', 'employee', $id, (string) $e['full_name'], ['date' => $date, 'kind' => $kind, 'paid' => $paid, 'note' => $note]);
        });

        return $this->detail($this->find($id));
    }

    public function deleteAbsence(int $id, int $absenceId): array
    {
        $this->actor->require('hr.manage', 'Anda tidak memiliki izin mencatat izin/sakit.');
        $e = $this->find($id);
        $a = $this->db->one('SELECT * FROM hr_absences WHERE id = ? AND employee_id = ?', [$absenceId, $id]) ?? throw ApiException::notFound('Catatan izin tidak ditemukan.');
        $this->db->run('DELETE FROM hr_absences WHERE id = ?', [$absenceId]);
        $this->audit->record('absence.deleted', 'employee', $id, (string) $e['full_name'], ['date' => $a['work_date'], 'kind' => $a['kind']]);

        return $this->detail($this->find($id));
    }

    // ------------------------------------------------------------------ pay components

    public function saveComponent(int $id, array $data, ?int $componentId = null): array
    {
        $this->actor->require('payroll.manage', 'Anda tidak memiliki izin mengatur gaji.');
        $e = $this->find($id);
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama komponen');
        $kind = $in->enum('kind', ['allowance', 'deduction'], null, 'Jenis');
        $basis = $in->enum('basis', ['per_period', 'per_present_day'], 'per_period', 'Dasar perhitungan');
        $amount = $in->dec('amount', 2, true, '0', true, '999999999999', 'Nominal');
        $active = $in->bool('is_active', true);
        $in->done();
        $this->db->transaction(function () use ($id, $e, $componentId, $name, $kind, $basis, $amount, $active): void {
            if ($componentId === null) {
                $cid = $this->db->insert('INSERT INTO hr_pay_components (employee_id, name, kind, basis, amount, is_active) VALUES (?, ?, ?, ?, ?, ?)', [$id, $name, $kind, $basis, $amount, (int) $active]);
                $this->audit->record('employee.pay_changed', 'employee', $id, (string) $e['full_name'], ['component_added' => compact('name', 'kind', 'basis', 'amount')] + ['component_id' => $cid]);
            } else {
                $old = $this->db->one('SELECT * FROM hr_pay_components WHERE id = ? AND employee_id = ?', [$componentId, $id]) ?? throw ApiException::notFound('Komponen tidak ditemukan.');
                $this->db->run('UPDATE hr_pay_components SET name = ?, kind = ?, basis = ?, amount = ?, is_active = ? WHERE id = ?', [$name, $kind, $basis, $amount, (int) $active, $componentId]);
                $this->audit->record('employee.pay_changed', 'employee', $id, (string) $e['full_name'], ['component_changed' => [
                    'from' => ['name' => $old['name'], 'kind' => $old['kind'], 'basis' => $old['basis'], 'amount' => $old['amount'], 'active' => (bool) $old['is_active']],
                    'to' => compact('name', 'kind', 'basis', 'amount') + ['active' => $active],
                ]]);
            }
        });

        return $this->detail($this->find($id));
    }

    public function setPhoto(int $id, Photos $photos, ?array $file): array
    {
        $e = $this->find($id);
        if (!$this->actor->can('hr.manage')) {
            throw ApiException::forbidden('Anda tidak memiliki izin mengubah foto karyawan.', 'permission_denied');
        }
        $p = $photos->store($file, 'employee', $id);
        if ($e['photo_id'] !== null) {
            $photos->softDelete((int) $e['photo_id']);
        }
        $this->db->run('UPDATE hr_employees SET photo_id = ? WHERE id = ?', [$p['id'], $id]);
        $this->audit->record('employee.photo_changed', 'employee', $id, (string) $e['full_name']);

        return $this->detail($this->find($id));
    }

    /** "08:00" / "08:00:00" → "08:00:00", else null. */
    public static function time(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:00)?$/', trim($v), $m) !== 1) {
            return null;
        }

        return $m[1] . ':' . $m[2] . ':00';
    }
}
