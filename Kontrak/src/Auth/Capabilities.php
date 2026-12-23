<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Auth;

/**
 * Maps the Portal role of a user who has access to the "contract" module onto what they may do here.
 * Issuing puts the company signature on a contract, so it is for the Owner unless the Owner switches
 * on "Admin boleh menerbitkan kontrak". Employees (staff) never see contracts.
 */
final class Capabilities
{
    public const ALL = [
        'contracts.manage', // buat dan ubah draft, lihat kontrak dan dokumen identitas
        'contracts.issue',  // terbitkan kontrak dengan tanda tangan perusahaan, kelola link
        'outlets.manage',   // data cabang untuk kontrak
        'settings.manage',  // data perusahaan, tanda tangan, template, aturan
        'audit.view',
    ];

    /**
     * @param list<string>|null $fromPortal
     * @return list<string>
     */
    public static function resolve(string $roleKey, ?array $fromPortal, array $settings = []): array
    {
        $ceiling = match ($roleKey) {
            'owner' => self::ALL,
            'admin' => array_merge(['contracts.manage', 'outlets.manage', 'audit.view'], ($settings['admin_can_issue'] ?? '0') === '1' ? ['contracts.issue'] : []),
            default => [],
        };

        return $fromPortal !== null && $roleKey !== 'owner' ? array_values(array_intersect($ceiling, $fromPortal)) : $ceiling;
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
