<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Database\Db;

final class ModuleRepository
{
    /** Supported per-module settings and their defaults (stored in module_settings). */
    public const SETTINGS = [
        'open_in_new_tab' => false,
        'notice' => null,
    ];

    public const STATUSES = ['active', 'coming_soon', 'unavailable'];

    /** Icons the portal knows how to draw. */
    public const ICONS = ['pos', 'cashflow', 'purchase', 'stock', 'absence', 'app', 'report', 'delivery', 'kitchen', 'users', 'guide'];

    public function __construct(private readonly Db $db)
    {
    }

    /** @return list<array<string, mixed>> modules with their settings merged in */
    public function all(): array
    {
        $modules = $this->db->all('SELECT * FROM modules ORDER BY sort_order, name');
        $settings = $this->db->all('SELECT module_id, setting_key, setting_value FROM module_settings');

        $byModule = [];
        foreach ($settings as $row) {
            $byModule[(int) $row['module_id']][(string) $row['setting_key']] = $row['setting_value'];
        }

        return array_map(fn (array $module): array => $this->withSettings($module, $byModule[(int) $module['id']] ?? []), $modules);
    }

    /** @return array<string, mixed>|null */
    public function findByKey(string $moduleKey): ?array
    {
        $module = $this->db->one('SELECT * FROM modules WHERE module_key = ?', [$moduleKey]);
        if ($module === null) {
            return null;
        }
        $raw = [];
        foreach ($this->db->all('SELECT setting_key, setting_value FROM module_settings WHERE module_id = ?', [$module['id']]) as $row) {
            $raw[(string) $row['setting_key']] = $row['setting_value'];
        }

        return $this->withSettings($module, $raw);
    }

    /**
     * @param list<string> $moduleKeys
     * @return array<string, int> module_key => id (unknown keys are left out)
     */
    public function idsByKeys(array $moduleKeys): array
    {
        if ($moduleKeys === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($moduleKeys), '?'));
        $ids = [];
        foreach ($this->db->all("SELECT id, module_key FROM modules WHERE module_key IN ($placeholders)", $moduleKeys) as $row) {
            $ids[(string) $row['module_key']] = (int) $row['id'];
        }

        return $ids;
    }

    public function saveSetting(int $moduleId, string $settingKey, mixed $value, int $updatedBy): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->run(
            'INSERT INTO module_settings (module_id, setting_key, setting_value, updated_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = ?, updated_by = ?',
            [$moduleId, $settingKey, $json, $updatedBy, $json, $updatedBy]
        );
    }

    /** @return array<string, int> module_key => number of users with explicit access */
    public function userCounts(): array
    {
        $counts = [];
        foreach ($this->db->all(
            "SELECT m.module_key, COUNT(u.id) AS total FROM modules m
             LEFT JOIN user_module_permissions p ON p.module_id = m.id
             LEFT JOIN app_users u ON u.id = p.user_id AND u.status <> 'inactive'
             GROUP BY m.module_key"
        ) as $row) {
            $counts[(string) $row['module_key']] = (int) $row['total'];
        }

        return $counts;
    }

    /** A module can be opened only when it is active and has a link. */
    public static function isLaunchable(array $module): bool
    {
        return $module['status'] === 'active' && is_string($module['url'] ?? null) && $module['url'] !== '';
    }

    /**
     * @param array<string, mixed>       $module
     * @param array<string, string|null> $raw
     * @return array<string, mixed>
     */
    private function withSettings(array $module, array $raw): array
    {
        $settings = [];
        foreach (self::SETTINGS as $key => $default) {
            $decoded = array_key_exists($key, $raw) && $raw[$key] !== null ? json_decode((string) $raw[$key], true) : null;
            $settings[$key] = $decoded ?? $default;
        }
        $module['settings'] = $settings;

        return $module;
    }
}
