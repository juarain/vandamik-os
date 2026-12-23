<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Input;

/** Module settings (Owner only to change). */
final class Settings
{
    public const DEFAULTS = [
        // Staff may type a shop name when the seller is not a registered supplier.
        'allow_unregistered_store' => true,
        // false (default) = stock only increases after an Admin confirms the goods arrived.
        'auto_receive_on_submit' => false,
        // Admin Purchase may make stock adjustments (Owner always can).
        'admin_can_adjust' => true,
        // Warn about the same invoice number from the same supplier within this many days.
        'duplicate_invoice_days' => 90,
    ];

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
            foreach ($db->all('SELECT setting_key, setting_value FROM inventory_settings') as $row) {
                $key = (string) $row['setting_key'];
                if (array_key_exists($key, self::DEFAULTS)) {
                    $decoded = json_decode((string) $row['setting_value'], true);
                    $values[$key] = $decoded ?? self::DEFAULTS[$key];
                }
            }
        } catch (\PDOException) {
            // Not installed yet: /health reports it; defaults keep the app answering.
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
        $actor->require('settings.manage', 'Hanya Owner yang dapat mengubah pengaturan.');
        $in = new Input($data);
        $changes = [];
        foreach (['allow_unregistered_store', 'auto_receive_on_submit', 'admin_can_adjust'] as $key) {
            if ($in->has($key)) {
                $changes[$key] = $in->bool($key);
            }
        }
        if ($in->has('duplicate_invoice_days')) {
            $days = $in->int('duplicate_invoice_days', true, 1, 3650, 'Rentang hari');
            if ($days !== null) {
                $changes['duplicate_invoice_days'] = $days;
            }
        }
        $in->done();
        if ($changes === []) {
            throw ApiException::badRequest('Tidak ada pengaturan yang diubah.');
        }

        $before = self::all($db);
        foreach ($changes as $key => $value) {
            $db->run(
                'INSERT INTO inventory_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                [$key, json_encode($value), $actor->userId]
            );
        }
        self::flush();
        $after = self::all($db);
        $diff = [];
        foreach ($changes as $key => $value) {
            if ($before[$key] !== $value) {
                $diff[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        $audit->record('settings.updated', 'settings', null, 'Pengaturan Inventory', $diff);

        return $after;
    }
}
