<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Input;
use VanDamik\Pos\Core\Outlet;

/**
 * POS configuration (store info, receipt/printer, shift & QRIS rules). Owner only to change.
 * What is printed on the receipt belongs to one outlet (pos_outlet_settings); the rest is the same everywhere.
 */
final class Settings
{
    public const DEFAULTS = [
        'store_name' => 'Van Damik',
        'store_address' => '',
        'store_phone' => '',
        'receipt_footer' => 'Terima kasih!',
        'receipt_show_logo' => true,
        'paper_width' => 58,
        'auto_print' => false,
        'require_shift' => true,
        'qris_expiry_minutes' => 15,
        'cashier_can_discount' => false,
        'cashier_can_void' => false,
        'quick_cash_amounts' => [10000, 20000, 50000, 100000],
    ];

    /** Own value per outlet; without one: the general value, or for address and phone what the outlet has in the Portal. */
    private const PER_OUTLET = ['store_name', 'store_address', 'store_phone', 'receipt_footer', 'receipt_show_logo', 'paper_width', 'auto_print'];

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public static function all(Db $db): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $values = self::DEFAULTS;
        try {
            foreach ($db->all('SELECT setting_key, setting_value FROM pos_settings') as $row) {
                $key = (string) $row['setting_key'];
                if (array_key_exists($key, self::DEFAULTS)) {
                    $decoded = json_decode((string) $row['setting_value'], true);
                    $values[$key] = $decoded ?? self::DEFAULTS[$key];
                }
            }
            $o = Outlet::current();
            if ((int) $o['id'] !== 1) {
                $values['store_address'] = $o['location_kind'] === 'address' ? (string) $o['location_text'] : '';
                $values['store_phone'] = (string) $o['phone'];
            }
            foreach ($db->all('SELECT setting_key, setting_value FROM pos_outlet_settings WHERE outlet_id = ?', [(int) $o['id']]) as $row) {
                if (in_array($row['setting_key'], self::PER_OUTLET, true)) {
                    $values[(string) $row['setting_key']] = json_decode((string) $row['setting_value'], true) ?? self::DEFAULTS[$row['setting_key']];
                }
            }
        } catch (\PDOException) {
            // not installed yet — /health reports it
        }

        return self::$cache = $values;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array<string, mixed> */
    public static function update(Db $db, Actor $actor, Audit $audit, array $data): array
    {
        $actor->require('settings.manage', 'Hanya Owner yang dapat mengubah pengaturan POS.');
        $in = new Input($data);
        $changes = [];
        foreach (['store_name' => 80, 'store_address' => 200, 'store_phone' => 40, 'receipt_footer' => 200] as $key => $max) {
            if ($in->has($key)) {
                $changes[$key] = $in->str($key, $max, $key === 'store_name', 'Kolom ini') ?? '';
            }
        }
        foreach (['receipt_show_logo', 'auto_print', 'require_shift', 'cashier_can_discount', 'cashier_can_void'] as $key) {
            if ($in->has($key)) {
                $changes[$key] = $in->bool($key);
            }
        }
        if ($in->has('paper_width')) {
            $width = (int) $in->raw('paper_width');
            if (!in_array($width, [58, 80], true)) {
                $in->error('paper_width', 'Ukuran kertas harus 58 atau 80 mm.');
            } else {
                $changes['paper_width'] = $width;
            }
        }
        if ($in->has('qris_expiry_minutes')) {
            $changes['qris_expiry_minutes'] = $in->int('qris_expiry_minutes', true, 2, 120, 'Batas waktu QRIS') ?? 15;
        }
        if ($in->has('quick_cash_amounts')) {
            $amounts = array_values(array_unique(array_filter(array_map('intval', (array) $in->raw('quick_cash_amounts')), static fn (int $v): bool => $v > 0 && $v <= 100000000)));
            sort($amounts);
            $changes['quick_cash_amounts'] = array_slice($amounts, 0, 6);
        }
        $in->done();
        if ($changes === []) {
            throw ApiException::badRequest('Tidak ada pengaturan yang diubah.');
        }

        $before = self::all($db);
        $outletId = array_intersect(array_keys($changes), self::PER_OUTLET) !== [] ? Outlet::id() : null;
        foreach ($changes as $key => $value) {
            $own = in_array($key, self::PER_OUTLET, true);
            $db->run(
                ($own ? 'INSERT INTO pos_outlet_settings (setting_key, setting_value, updated_by, outlet_id) VALUES (?, ?, ?, ?)'
                    : 'INSERT INTO pos_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)') . '
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                array_merge([$key, json_encode($value, JSON_UNESCAPED_UNICODE), $actor->userId], $own ? [$outletId] : [])
            );
        }
        self::flush();
        $diff = [];
        foreach ($changes as $key => $value) {
            if ($before[$key] !== $value) {
                $diff[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        $audit->record('settings.updated', 'settings', null, 'Pengaturan POS', $diff);

        return self::all($db);
    }
}
