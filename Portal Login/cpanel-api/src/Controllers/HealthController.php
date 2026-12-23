<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Database\Db;

/**
 * GET /v1/health — public setup check. Reports only whether each part is
 * configured and reachable; never versions, hosts, or secrets.
 */
final class HealthController
{
    /** Newest schema version this code needs (see database/migrations). */
    public const SCHEMA_VERSION = '2026_12_22_001';

    public function __construct(
        private readonly Db $db,
        private readonly bool $mailConfigured,
        private readonly bool $storageWritable,
    ) {
    }

    public function show(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';

        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                try {
                    $latest = $this->db->scalar('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1');
                    $schema = $latest === null ? 'missing' : (strcmp((string) $latest, self::SCHEMA_VERSION) >= 0 ? 'ok' : 'outdated');
                } catch (\PDOException) {
                    $schema = 'missing';
                }
            } catch (\PDOException) {
                $database = 'error';
            }
        }

        $healthy = $database === 'ok' && $schema === 'ok' && $this->storageWritable;

        return [
            'service' => 'van-damik-os-api',
            'status' => $healthy ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'login' => 'portal',
            'storage' => $this->storageWritable ? 'ok' : 'not_writable',
            'mail' => $this->mailConfigured ? 'configured' : 'not_configured',
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }
}
