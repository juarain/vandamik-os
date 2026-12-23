<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

/**
 * Provinces, regencies and districts of Indonesia (Kepmendagri 300.2.2-2138/2025, dataset cahyadsn/wilayah, MIT).
 * database/wilayah.json: {"51": {"n": "Bali", "k": {"03": {"n": "Kabupaten Badung", "c": ["Mengwi", …]}}}}
 */
final class Regions
{
    /** @var array<string, array{n: string, k: array<string, array{n: string, c: list<string>}>}>|null */
    private static ?array $data = null;

    private static function data(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(CT_ROOT . '/database/wilayah.json'), true) ?: [];
    }

    public static function province(?string $code): ?string
    {
        return $code === null ? null : (self::data()[$code]['n'] ?? null);
    }

    /** "51.03" → "Kabupaten Badung" */
    public static function regency(?string $code): ?string
    {
        [$p, $k] = array_pad(explode('.', (string) $code), 2, '');

        return self::data()[$p]['k'][$k]['n'] ?? null;
    }

    public static function belongs(?string $regency, ?string $province): bool
    {
        return $regency !== null && $province !== null && str_starts_with($regency, $province . '.') && self::regency($regency) !== null;
    }

    /** @return list<string> */
    public static function districts(?string $regency): array
    {
        [$p, $k] = array_pad(explode('.', (string) $regency), 2, '');

        return self::data()[$p]['k'][$k]['c'] ?? [];
    }

    /** The official spelling of a district in this regency, or null. */
    public static function district(?string $regency, ?string $name): ?string
    {
        foreach (self::districts($regency) as $d) {
            if (mb_strtolower($d) === mb_strtolower(trim((string) $name))) {
                return $d;
            }
        }

        return null;
    }

    /** Region names somebody in this regency is likely to type: used to spot spelling mistakes. @return list<string> */
    public static function nearby(?string $province, ?string $regency): array
    {
        $names = self::districts($regency);
        foreach (self::data()[(string) $province]['k'] ?? [] as $k) {
            $names[] = (string) preg_replace('/^(Kabupaten|Kota Administrasi|Kota) /', '', $k['n']);
        }
        if (self::province($province) !== null) {
            $names[] = (string) self::province($province);
        }

        return array_values(array_unique($names));
    }
}
