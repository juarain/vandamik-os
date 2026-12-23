<?php

declare(strict_types=1);

namespace VanDamik\Panduan\Auth;

/**
 * Maps the Portal role (owner/admin/staff) of a user who has access to the "knowledge"
 * module onto what they may do here. Roles and app access are managed ONLY in the Portal.
 */
final class Capabilities
{
    public const ALL = [
        'guides.read',    // baca panduan
        'guides.manage',  // tulis, ubah, sembunyikan; lihat siapa yang sudah paham
        'audit.view',     // log aktivitas
    ];

    private const ROLE_DEFAULTS = [
        'owner' => self::ALL,
        'admin' => self::ALL,
        'staff' => ['guides.read'],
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
