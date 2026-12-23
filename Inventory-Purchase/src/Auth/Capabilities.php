<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the
 * "purchase" module onto what they may do inside Inventory & Purchase.
 *
 * The Portal stays the only place where roles and app access are managed.
 * If the Portal later sends per-module capabilities in /v1/access/check
 * (field "capabilities"), those are used instead — capped by the role's
 * ceiling below, so a capability can never exceed what the role allows.
 */
final class Capabilities
{
    public const ALL = [
        'stock.view',           // lihat daftar & detail stok
        'stock.history',        // lihat riwayat pergerakan stok
        'stock.adjust',         // penyesuaian stok (stock opname, rusak, stok awal)
        'purchase.create',      // input pembelian (draft & kirim)
        'purchase.view_all',    // lihat pembelian semua orang
        'purchase.review',      // setujui / kembalikan / tolak / batalkan
        'purchase.receive',     // konfirmasi penerimaan barang (stok masuk)
        'master.manage',        // bahan baku, kategori, satuan, supplier
        'reports.view',         // laporan pembelian & stok
        'audit.view',           // log audit
        'settings.manage',      // pengaturan modul (Owner)
    ];

    private const ROLE_DEFAULTS = [
        'owner' => self::ALL,
        'admin' => [
            'stock.view', 'stock.history', 'stock.adjust', 'purchase.create', 'purchase.view_all',
            'purchase.review', 'purchase.receive', 'master.manage', 'reports.view', 'audit.view',
        ],
        // Staff Purchase: INPUT pembelian dan LIHAT stok saja.
        'staff' => ['stock.view', 'purchase.create'],
    ];

    /**
     * @param list<string>|null    $fromPortal optional per-module capabilities sent by the Portal
     * @param array<string, mixed> $settings   module settings (admin_can_adjust)
     * @return list<string>
     */
    public static function resolve(string $roleKey, ?array $fromPortal, array $settings = []): array
    {
        $ceiling = self::ROLE_DEFAULTS[$roleKey] ?? self::ROLE_DEFAULTS['staff'];
        $caps = $fromPortal !== null && $roleKey !== 'owner'
            ? array_values(array_intersect($ceiling, $fromPortal))
            : $ceiling;

        if ($roleKey === 'admin' && ($settings['admin_can_adjust'] ?? true) === false) {
            $caps = array_values(array_diff($caps, ['stock.adjust']));
        }

        return array_values(array_unique($caps));
    }

    public static function roleLabel(string $roleKey): string
    {
        return match ($roleKey) {
            'owner' => 'Owner',
            'admin' => 'Admin Purchase',
            default => 'Staff Purchase',
        };
    }
}
