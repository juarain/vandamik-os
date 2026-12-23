<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Core;

/**
 * Installs and upgrades the contract tables (ct_*) automatically.
 *
 * Fresh database: the first request runs database/install.sql (CREATE TABLE IF NOT EXISTS +
 * INSERT IGNORE only, so it never overwrites anything). Later versions add their steps to
 * MIGRATIONS. The run is serialised with a named lock and remembered with a flag file.
 * Needs CREATE/ALTER/INDEX/REFERENCES once; afterwards SELECT/INSERT/UPDATE/DELETE is enough.
 */
final class Schema
{
    public const VERSION = 'ct_2026_12_22_003';

    /** @var array<string, array{description: string, steps: list<array<int, string>>}> */
    private const MIGRATIONS = [
        'ct_2026_12_22_002' => ['description' => 'Pasal pengunduran diri di template kontrak', 'steps' => [['call', 'resignation']]],
        'ct_2026_12_22_003' => ['description' => 'Hari dan jam kerja cabang terstruktur; aturan istirahat dilepas dari template', 'steps' => [
            ['column', 'ct_outlet_profiles', 'work_weekdays', "VARCHAR(7) NULL COMMENT 'hari kerja, 1=Senin … 7=Minggu' AFTER pic_name"],
            ['column', 'ct_outlet_profiles', 'open_time', 'TIME NULL AFTER work_weekdays'],
            ['column', 'ct_outlet_profiles', 'close_time', 'TIME NULL AFTER open_time'],
            ['call', 'worktime'],
        ]],
    ];

    public static function ensure(Db $db, string $storage, string $databaseName): void
    {
        if (!$db->isConfigured()) {
            return;
        }
        $flag = rtrim($storage, '/\\') . '/cache/schema-' . self::VERSION . '-' . substr(md5($databaseName), 0, 8) . '.ok';
        if (is_file($flag)) {
            return;
        }
        try {
            $applied = self::migrate($db);
            if ($applied !== null) {
                \VanDamik\Kontrak\Domain\Templates::seed($db);
                @file_put_contents($flag, gmdate('c') . ' ' . implode(',', $applied) . "\n");
            }
        } catch (\PDOException $e) {
            error_log('VanDamik Kontrak migration failed: ' . $e->getMessage());
        }
    }

    /** @return list<string>|null versions applied now; null when the schema could not be installed */
    public static function migrate(Db $db): ?array
    {
        $done = self::done($db);
        if ($done !== null && in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_ct_migrate', 15)");
        try {
            $applied = [];
            $done = self::done($db);
            if ($done === null) {
                self::install($db);
                $done = self::done($db);
                if ($done === null) {
                    return null;
                }
                $applied[] = 'install';
            }
            foreach (self::MIGRATIONS as $version => $m) {
                if (in_array($version, $done, true)) {
                    continue;
                }
                foreach ($m['steps'] as $step) {
                    self::step($db, $step);
                }
                $db->run('INSERT IGNORE INTO ct_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_ct_migrate')");
            }
        }
    }

    /** @return list<string>|null */
    private static function done(Db $db): ?array
    {
        try {
            return array_map('strval', array_column($db->all('SELECT version FROM ct_migrations'), 'version'));
        } catch (\PDOException) {
            return null;
        }
    }

    /** Runs database/install.sql statement by statement (the file has no procedures). */
    public static function install(Db $db): void
    {
        $sql = (string) file_get_contents(CT_ROOT . '/database/install.sql');
        foreach (self::statements($sql) as $statement) {
            $db->pdo()->exec($statement);
        }
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        $statements = [];
        $buf = '';
        $inQuote = false;
        foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
            if (!$inQuote && preg_match('/^\s*--/', $line) === 1) {
                continue;
            }
            $buf .= $line . "\n";
            $inQuote = (substr_count(str_replace("\\'", '', $buf), "'") % 2) === 1;
            if (!$inQuote && preg_match('/;\s*$/', $line) === 1) {
                if (trim($buf) !== '') {
                    $statements[] = $buf;
                }
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            $statements[] = $buf;
        }

        return $statements;
    }

    /** @param array<int, string> $step */
    private static function step(Db $db, array $step): void
    {
        if ($step[0] === 'table' || $step[0] === 'seed') {
            $db->pdo()->exec($step[2]);
            return;
        }
        if ($step[0] === 'call') {
            match ($step[1]) {
                'resignation' => \VanDamik\Kontrak\Domain\Templates::addResignation($db),
                'worktime' => \VanDamik\Kontrak\Domain\Templates::dropBreakRule($db),
            };
            return;
        }
        [$kind, $table, $name, $definition] = $step;
        if ($kind === 'column') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
            }
        } elseif ($kind === 'modify') {
            // step[4] = the wanted data type; nothing happens when the column already has it.
            $type = strtolower((string) $db->scalar('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]));
            if ($type !== '' && $type !== strtolower($step[4])) {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'index') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD INDEX `$name` $definition");
            }
        }
    }
}
