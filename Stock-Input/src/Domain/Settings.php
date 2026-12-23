<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Audit;
use VanDamik\StockInput\Core\Db;

/** The few rules of Stock Input, set by the Owner/Admin. */
final class Settings
{
    /** key => [type, default, label, hint, min, max] */
    public const DEFS = [
        'count_requires_attendance' => ['bool', true, 'Hitung stok hanya setelah absen masuk', 'Berlaku untuk karyawan yang wajib absen di aplikasi Karyawan.'],
        'delivery_photo_required' => ['bool', true, 'Wajib foto saat barang datang', 'Minimal satu foto barang atau nota sebelum hasil cek dikirim.'],
        'problem_photo_required' => ['bool', true, 'Wajib foto kalau ada barang rusak', 'Berlaku saat cek barang datang dan saat lapor barang rusak.'],
        'photo_max_mb' => ['int', 8, 'Ukuran foto paling besar (MB)', '', 1, 15],
    ];

    /** @return array<string, int|bool> */
    public static function all(Db $db): array
    {
        $out = array_map(static fn (array $d): int|bool => $d[1], self::DEFS);
        try {
            foreach ($db->all('SELECT setting_key, setting_value FROM stockin_settings') as $row) {
                $key = (string) $row['setting_key'];
                if (isset(self::DEFS[$key])) {
                    $out[$key] = self::DEFS[$key][0] === 'bool' ? $row['setting_value'] === 'true' : (int) $row['setting_value'];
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
        foreach (self::DEFS as $key => $d) {
            $fields[] = ['key' => $key, 'type' => $d[0], 'label' => $d[2], 'hint' => $d[3], 'value' => $values[$key], 'min' => $d[4] ?? null, 'max' => $d[5] ?? null];
        }

        return ['values' => $values, 'fields' => $fields];
    }

    public static function update(Db $db, Actor $actor, Audit $audit, array $data): array
    {
        $actor->require('settings.manage', 'Hanya Owner/Admin yang dapat mengubah aturan.');
        $before = self::all($db);
        $errors = [];
        $changes = [];
        foreach ($data as $key => $value) {
            $def = self::DEFS[$key] ?? null;
            if ($def === null) {
                $errors[(string) $key] = 'Pengaturan tidak dikenal.';
            } elseif ($def[0] === 'bool' ? !is_bool($value) : (!is_int($value) || $value < $def[4] || $value > $def[5])) {
                $errors[$key] = $def[0] === 'bool' ? 'Pilih ya atau tidak.' : "Isi antara {$def[4]} dan {$def[5]}.";
            } elseif ($before[$key] !== $value) {
                $changes[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        if ($changes !== []) {
            $db->transaction(function () use ($db, $changes, $actor, $audit): void {
                foreach ($changes as $key => $c) {
                    $db->run(
                        'INSERT INTO stockin_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                        [$key, is_bool($c['to']) ? ($c['to'] ? 'true' : 'false') : (string) $c['to'], $actor->userId]
                    );
                }
                $audit->record('settings.updated', 'settings', null, 'Aturan Stock Input', ['changes' => $changes]);
            });
        }

        return self::view($db);
    }
}
