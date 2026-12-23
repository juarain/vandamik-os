<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the
 * "cashflow" module onto what they may do inside Van Damik Cashflow.
 *
 * Roles and app access are managed ONLY in the Portal. If the Portal later sends
 * per-module capabilities in /v1/access/check ("capabilities"), they are used
 * instead, capped by the role ceiling below (Owner always has everything).
 */
final class Capabilities
{
    public const ALL = [
        'cashflow.view',      // dashboard, saldo, riwayat & detail transaksi, pembayaran pembelian (lihat)
        'cashflow.record',    // catat uang masuk/keluar manual, pindah saldo, bayar pembelian
        'cashflow.reverse',   // batalkan (koreksi) transaksi dengan alasan
        'cashflow.master',    // kelola akun kas/bank dan kategori
        'audit.view',         // log aktivitas
        'settings.manage',    // pengaturan integrasi, tanggal mulai, reset data (Owner)
    ];

    private const ROLE_DEFAULTS = [
        'owner' => self::ALL,
        'admin' => ['cashflow.view', 'cashflow.record', 'cashflow.reverse', 'cashflow.master', 'audit.view'],
        // Staff tidak melihat keuangan usaha. Kas shift tetap dicatat kasir di POS dan masuk ke sini otomatis.
        'staff' => [],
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
            default => 'Staff',
        };
    }
}
