<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the "stock_input"
 * module onto what they may do here. Roles and app access are managed ONLY in the Portal.
 *
 * Staff only report what they see: their input never changes stock by itself.
 */
final class Capabilities
{
    public const ALL = [
        'stock.input',      // cek barang datang, hitung stok, lapor stok
        'stock.review',     // setujui / minta cek ulang; baru di sini stok berubah
        'items.manage',     // atur bahan yang dihitung dan contoh fotonya
        'settings.manage',  // aturan aplikasi
        'audit.view',       // log aktivitas
    ];

    private const ROLE_DEFAULTS = [
        'owner' => self::ALL,
        'admin' => self::ALL,
        'staff' => ['stock.input'],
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
