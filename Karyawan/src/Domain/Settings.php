<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;

/**
 * Attendance rules set by the Owner/Admin, per outlet. The order of opening and closing the store is
 * not a setting: it always applies (see Flow) and is only lifted by a recorded override.
 */
final class Settings
{
    /** key => [type, default, label, min, max]; type "geo" = a coordinate as text, empty = not set yet */
    public const DEFS = [
        'location_enabled' => ['bool', false, 'Absen hanya bisa di lokasi toko (GPS)'],
        'location_lat' => ['geo', null, 'Garis lintang toko', -90, 90],
        'location_lng' => ['geo', null, 'Garis bujur toko', -180, 180],
        'location_radius_m' => ['int', 100, 'Jarak paling jauh dari toko (meter)', 10, 5000],
        'clock_in_schedule_only' => ['bool', true, 'Absen masuk hanya pada jam kerja sesuai jadwal'],
        'clock_in_early_minutes' => ['int', 60, 'Absen masuk dibuka berapa menit sebelum jam kerja', 0, 60],
        'attendance_photo_required' => ['bool', true, 'Absen wajib dengan foto wajah (kamera langsung)'],
        'late_tolerance_minutes' => ['int', 0, 'Toleransi terlambat (menit)', 0, 240],
        'photo_max_mb' => ['int', 8, 'Ukuran foto maksimal (MB)', 1, 15],
    ];

    /** Where the store is: never taken over from another outlet. */
    private const PLACE = ['location_enabled', 'location_lat', 'location_lng', 'location_radius_m'];
    /** The same for the whole system. */
    private const GLOBAL_KEYS = ['photo_max_mb'];

    /**
     * Rules of the outlet this request works in: its own values, otherwise the general ones
     * (the place of the store always starts empty for a new outlet).
     *
     * @return array<string, int|bool|string|null>
     */
    public static function all(Db $db): array
    {
        $out = [];
        foreach (self::DEFS as $key => $def) {
            $out[$key] = $def[1];
        }
        try {
            foreach ($db->all('SELECT setting_key, setting_value FROM hr_settings') as $row) {
                $key = (string) $row['setting_key'];
                if (!isset(self::DEFS[$key]) || in_array($key, self::PLACE, true)) {
                    continue;
                }
                $out[$key] = self::cast(self::DEFS[$key][0], (string) $row['setting_value'], self::DEFS[$key][1]);
            }
            foreach ($db->all('SELECT setting_key, setting_value FROM hr_outlet_settings WHERE outlet_id = ?', [(int) Outlet::current()['id']]) as $row) {
                $key = (string) $row['setting_key'];
                if (isset(self::DEFS[$key]) && !in_array($key, self::GLOBAL_KEYS, true)) {
                    $out[$key] = self::cast(self::DEFS[$key][0], (string) $row['setting_value'], self::DEFS[$key][1]);
                }
            }
        } catch (\PDOException) {
            // Table not installed yet: defaults.
        }

        return $out;
    }

    public static function view(Db $db): array
    {
        $values = self::all($db);
        $fields = [];
        foreach (self::DEFS as $key => $def) {
            $fields[] = ['key' => $key, 'type' => $def[0], 'label' => $def[2], 'value' => $values[$key], 'min' => $def[3] ?? null, 'max' => $def[4] ?? null];
        }

        return ['values' => $values, 'fields' => $fields];
    }

    public static function update(Db $db, Actor $actor, Audit $audit, array $data): array
    {
        $actor->require('settings.manage', 'Hanya Owner/Admin yang dapat mengubah aturan.');
        $outletId = Outlet::id();
        $before = self::all($db);
        $errors = [];
        $changes = [];
        $writes = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || !isset(self::DEFS[$key])) {
                $errors[(string) $key] = 'Pengaturan tidak dikenal.';
                continue;
            }
            $def = self::DEFS[$key];
            if ($def[0] === 'bool') {
                if (!is_bool($value)) {
                    $errors[$key] = 'Pilih ya atau tidak.';
                    continue;
                }
                $stored = $value ? 'true' : 'false';
            } elseif ($def[0] === 'geo') {
                if ($value === null || $value === '') {
                    $value = null;
                    $stored = '';
                } elseif (!is_numeric($value) || (float) $value < $def[3] || (float) $value > $def[4]) {
                    $errors[$key] = 'Titik lokasi tidak valid.';
                    continue;
                } else {
                    $value = number_format((float) $value, 6, '.', '');
                    $stored = $value;
                }
            } else {
                if (!is_int($value) && !(is_string($value) && preg_match('/^\d{1,4}$/', $value) === 1)) {
                    $errors[$key] = 'Isi dengan angka bulat.';
                    continue;
                }
                $value = (int) $value;
                if ($value < $def[3] || $value > $def[4]) {
                    $errors[$key] = "Isi antara {$def[3]} dan {$def[4]}.";
                    continue;
                }
                $stored = (string) $value;
            }
            if ($before[$key] !== $value) {
                $changes[$key] = ['from' => $before[$key], 'to' => $value];
            }
            $writes[$key] = $stored;
        }
        $get = static fn (string $k) => array_key_exists($k, $writes) ? self::cast(self::DEFS[$k][0], $writes[$k], self::DEFS[$k][1]) : $before[$k];
        if (!isset($errors['location_lat']) && !isset($errors['location_lng']) && $get('location_enabled') && ($get('location_lat') === null || $get('location_lng') === null)) {
            $errors['location_enabled'] = 'Tentukan titik lokasi toko dulu sebelum mengaktifkan aturan ini.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        $db->transaction(function () use ($db, $writes, $changes, $actor, $audit, $outletId): void {
            foreach ($writes as $key => $stored) {
                $global = in_array($key, self::GLOBAL_KEYS, true);
                $db->run(
                    ($global ? 'INSERT INTO hr_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)'
                        : 'INSERT INTO hr_outlet_settings (setting_key, setting_value, updated_by, outlet_id) VALUES (?, ?, ?, ?)') . '
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                    $global ? [$key, $stored, $actor->userId] : [$key, $stored, $actor->userId, $outletId]
                );
            }
            if ($changes !== []) {
                $audit->record('settings.updated', 'settings', null, 'Aturan operasional', ['changes' => $changes]);
            }
        });

        return self::view($db);
    }

    private static function cast(string $type, string $value, int|bool|null $default): int|bool|string|null
    {
        if ($type === 'geo') {
            return is_numeric($value) ? number_format((float) $value, 6, '.', '') : null;
        }
        if ($type === 'bool') {
            return in_array(strtolower($value), ['1', 'true', 'yes'], true);
        }

        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $default;
    }
}
