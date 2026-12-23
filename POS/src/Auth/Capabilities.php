<?php

declare(strict_types=1);

namespace VanDamik\Pos\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the
 * "pos" module onto what they may do inside Van Damik POS.
 *
 * Roles and app access are managed ONLY in the Portal. If the Portal later
 * sends per-module capabilities in /v1/access/check ("capabilities"), they are
 * used instead, capped by the role ceiling below.
 */
final class Capabilities
{
    public const ALL = [
        'pos.sell',               // buka kasir, buat transaksi, buka/tutup shift sendiri
        'transactions.view_own',  // lihat transaksi sendiri
        'transactions.view_all',  // lihat semua transaksi
        'discount.apply',         // beri diskon
        'transactions.void',      // batalkan transaksi lunas (alasan + audit + stok dibalik)
        'transactions.manual',    // input transaksi manual di Backoffice
        'catalog.manage',         // produk, kategori, variasi, add-on
        'bom.manage',             // resep / BOM
        'stock.view',             // lihat stok (read-only)
        'stock.history',          // lihat riwayat pergerakan stok
        'shifts.view_all',        // lihat shift semua kasir
        'cash.categories',        // kelola kategori pemasukan/pengeluaran kas shift (kasir hanya memakai)
        'reports.view',           // laporan penjualan
        'settings.manage',        // pengaturan POS, metode pembayaran, QRIS, printer
        'audit.view',             // log audit
    ];

    private const ROLE_DEFAULTS = [
        'owner' => self::ALL,
        'admin' => [
            'pos.sell', 'transactions.view_own', 'transactions.view_all', 'discount.apply', 'transactions.void',
            'transactions.manual', 'catalog.manage', 'bom.manage', 'stock.view', 'stock.history', 'shifts.view_all',
            'cash.categories', 'reports.view', 'audit.view',
        ],
        // Kasir
        'staff' => ['pos.sell', 'transactions.view_own', 'stock.view'],
    ];

    /** Extras an Owner may switch on for cashiers in POS settings (still capped by nothing above staff's needs). */
    private const CASHIER_TOGGLES = [
        'cashier_can_discount' => 'discount.apply',
        'cashier_can_void' => 'transactions.void',
    ];

    /**
     * @param list<string>|null    $fromPortal
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function resolve(string $roleKey, ?array $fromPortal, array $settings = []): array
    {
        $ceiling = self::ROLE_DEFAULTS[$roleKey] ?? self::ROLE_DEFAULTS['staff'];
        if ($roleKey === 'staff') {
            foreach (self::CASHIER_TOGGLES as $setting => $cap) {
                if (($settings[$setting] ?? false) === true) {
                    $ceiling[] = $cap;
                }
            }
        }
        $caps = $fromPortal !== null && $roleKey !== 'owner' ? array_values(array_intersect($ceiling, $fromPortal)) : $ceiling;

        return array_values(array_unique($caps));
    }

    public static function roleLabel(string $roleKey): string
    {
        return match ($roleKey) {
            'owner' => 'Owner',
            'admin' => 'Admin',
            default => 'Kasir',
        };
    }
}
