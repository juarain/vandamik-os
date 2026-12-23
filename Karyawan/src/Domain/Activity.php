<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/** Readable activity log (hr_audit_logs) with filters. */
final class Activity
{
    public const LABELS = [
        'attendance.clock_in' => 'Absen masuk',
        'attendance.clock_out' => 'Absen pulang',
        'report.opening_started' => 'Mulai laporan buka toko',
        'report.opening_submitted' => 'Kirim laporan buka toko',
        'report.closing_started' => 'Mulai laporan tutup toko',
        'report.closing_submitted' => 'Kirim laporan tutup toko',
        'report.reopened' => 'Buka kembali laporan',
        'stock.started' => 'Mulai laporan stok',
        'stock.submitted' => 'Kirim laporan stok',
        'stock.resubmitted' => 'Kirim ulang laporan stok',
        'stock.approved' => 'Setujui laporan stok',
        'stock.rejected' => 'Tolak laporan stok',
        'employee.created' => 'Tambah karyawan',
        'employee.updated' => 'Ubah data karyawan',
        'employee.status_changed' => 'Ubah status karyawan',
        'employee.pay_changed' => 'Ubah pengaturan gaji',
        'employee.deleted' => 'Hapus karyawan',
        'employee.photo_changed' => 'Ganti foto karyawan',
        'schedule.updated' => 'Ubah jadwal mingguan',
        'schedule.override_saved' => 'Atur jadwal khusus',
        'schedule.override_deleted' => 'Hapus jadwal khusus',
        'absence.saved' => 'Catat izin/sakit/cuti',
        'absence.deleted' => 'Hapus izin/sakit/cuti',
        'override.cashier_without_opening' => 'Izin khusus: buka kasir tanpa laporan buka',
        'override.clock_out' => 'Izin khusus: absen pulang',
        'override.report_incomplete' => 'Izin khusus: laporan belum lengkap',
        'override.attendance_exception' => 'Izin khusus: absen di luar lokasi/jam',
        'override.new_session' => 'Izin khusus: absen walau sesi lama belum ditutup',
        'override.report_without_cashier' => 'Izin khusus: laporan buka tanpa buka kasir',
        'override.closing_early' => 'Izin khusus: tutup toko lebih awal',
        'override.manual_clock_in' => 'Absen masuk oleh Admin',
        'override.force_clock_out' => 'Absen pulang oleh Admin',
        'override.attendance_edit' => 'Koreksi jam absensi',
        'payroll.created' => 'Buat penggajian',
        'payroll.recomputed' => 'Hitung ulang gaji',
        'payroll.line_added' => 'Tambah baris gaji',
        'payroll.line_removed' => 'Hapus baris gaji',
        'payroll.finalized' => 'Finalkan gaji',
        'payroll.deleted' => 'Hapus draf penggajian',
        'payroll.paid' => 'Catat pembayaran gaji',
        'payroll.payment_reversed' => 'Batalkan pembayaran gaji',
        'payroll.proof_added' => 'Unggah bukti pembayaran gaji',
        'checklist.created' => 'Tambah tugas laporan',
        'checklist.updated' => 'Ubah tugas laporan',
        'checklist.reordered' => 'Ubah urutan tugas',
        'checklist.deactivated' => 'Nonaktifkan tugas',
        'checklist.deleted' => 'Hapus tugas',
        'checklist.example_set' => 'Unggah contoh foto',
        'checklist.example_removed' => 'Hapus contoh foto',
        'stockcheck.item_added' => 'Tambah bahan laporan stok',
        'stockcheck.item_updated' => 'Ubah bahan laporan stok',
        'stockcheck.item_removed' => 'Hapus bahan laporan stok',
        'stockcheck.example_set' => 'Unggah contoh foto stok',
        'settings.updated' => 'Ubah aturan operasional',
    ];
    public const GROUPS = ['attendance' => 'Absensi', 'report' => 'Laporan toko', 'override' => 'Izin khusus',
        'payroll' => 'Penggajian', 'employee' => 'Data karyawan', 'schedule' => 'Jadwal', 'checklist' => 'Daftar tugas', 'settings' => 'Pengaturan'];

    /** @param list<array<string, mixed>> $rows */
    public static function rows(array $rows): array
    {
        return array_map(static fn (array $a): array => [
            'id' => (int) $a['id'],
            'action' => (string) $a['action'],
            'label' => self::LABELS[$a['action']] ?? (string) $a['action'],
            'actor_name' => $a['actor_name'],
            'target_type' => $a['target_type'],
            'target_label' => $a['target_label'],
            'context' => $a['context'] !== null ? json_decode((string) $a['context'], true) : null,
            'created_at' => (string) $a['created_at'],
        ], $rows);
    }

    public static function list(Db $db, Actor $actor, array $f, int $limit, int $offset, int $page): array
    {
        $where = [];
        $params = [];
        if (!$actor->can('audit.view') && !$actor->can('hr.view')) {
            $where[] = 'actor_id = ?';
            $params[] = $actor->userId;
        } elseif (!empty($f['employee_id']) && !Employees::inReach($db, (int) $f['employee_id'])) {
            $where[] = '1 = 0';
        } elseif (!empty($f['employee_id'])) {
            $e = $db->one('SELECT user_id, full_name FROM hr_employees WHERE id = ?', [(int) $f['employee_id']]);
            if ($e !== null) {
                $where[] = "(actor_id = ? OR (target_type IN ('employee','attendance') AND target_label = ?))";
                array_push($params, (int) $e['user_id'], $e['full_name']);
            }
        }
        if ($actor->can('hr.view')) {
            $where[] = '(outlet_id IS NULL OR ' . Outlet::sql() . ')';
        }
        if (!empty($f['group']) && isset(self::GROUPS[$f['group']])) {
            $where[] = 'action LIKE ?';
            $params[] = $f['group'] . '%';
        }
        if (!empty($f['from']) && !empty($f['to'])) {
            [$a, $b] = Support::utcRange($f['from'], $f['to']);
            $where[] = 'created_at >= ? AND created_at < ?';
            array_push($params, $a, $b);
        }
        $sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $db->scalar("SELECT COUNT(*) FROM hr_audit_logs $sql", $params);

        return [
            'items' => self::rows($db->all("SELECT * FROM hr_audit_logs $sql ORDER BY id DESC LIMIT $limit OFFSET $offset", $params)),
            'groups' => self::GROUPS,
            'total' => $total, 'page' => $page, 'per_page' => $limit,
        ];
    }
}
