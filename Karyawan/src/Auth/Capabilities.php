<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the
 * "absence" module (Van Damik Karyawan) onto what they may do here.
 *
 * Roles and app access are managed ONLY in the Portal. If the Portal sends per-module
 * capabilities in /v1/access/check ("capabilities"), they are used instead, capped by
 * the role ceiling below (Owner always has everything).
 *
 * Everything a staff member does is about THEMSELVES: their attendance, the store reports
 * of the day, their own pay. Everything about other people needs hr.view or more.
 *
 * Owner and Admin MANAGE this app; they are not employees in it. They have no self.work and no
 * reports.submit, so they can never clock in or fill in a store report.
 */
final class Capabilities
{
    public const ALL = [
        'self.work',          // absen masuk/pulang sendiri, lihat jadwal, riwayat & gaji sendiri
        'reports.submit',     // isi laporan buka toko dan tutup toko
        'hr.view',            // dashboard admin, data & absensi semua karyawan, laporan
        'hr.manage',          // tambah/ubah karyawan, jadwal, izin/sakit
        'checklist.manage',   // daftar tugas buka/tutup toko dan contoh foto
        'payroll.manage',     // atur gaji, hitung gaji, finalkan, catat pembayaran
        'override',           // izin khusus (darurat) dengan alasan + jejak audit
        'settings.manage',    // aturan absensi & alur operasional
        'audit.view',         // log aktivitas
    ];

    private const MANAGE = ['hr.view', 'hr.manage', 'checklist.manage', 'payroll.manage', 'override', 'settings.manage', 'audit.view'];
    private const ROLE_DEFAULTS = [
        'owner' => self::MANAGE,
        'admin' => self::MANAGE,
        'staff' => ['self.work', 'reports.submit'],
    ];

    /**
     * @param list<string>|null $fromPortal
     * @return list<string>
     */
    public static function resolve(string $roleKey, ?array $fromPortal, array $settings = []): array
    {
        $ceiling = self::ROLE_DEFAULTS[$roleKey] ?? self::ROLE_DEFAULTS['staff'];
        $caps = $fromPortal !== null && $roleKey !== 'owner' ? array_values(array_intersect($ceiling, $fromPortal)) : $ceiling;

        return array_values(array_unique($caps));
    }

    public static function roleLabel(string $roleKey): string
    {
        return match ($roleKey) {
            'owner' => 'Owner',
            'admin' => 'Admin',
            default => 'Karyawan',
        };
    }
}
