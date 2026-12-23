<?php

declare(strict_types=1);

namespace VanDamik\Panduan\Domain;

use VanDamik\Panduan\Auth\Actor;
use VanDamik\Panduan\Core\Db;
use VanDamik\Panduan\Core\Support;

/** Readable activity log (kb_audit_logs) with filters. */
final class Activity
{
    public const LABELS = [
        'guide.created' => 'Tulis panduan baru',
        'guide.updated' => 'Ubah panduan',
        'guide.hidden' => 'Sembunyikan panduan',
        'guide.shown' => 'Tampilkan panduan',
        'guide.restored' => 'Kembalikan panduan bawaan',
        'guide.deleted' => 'Hapus panduan',
    ];
    public const GROUPS = ['guide' => 'Panduan'];

    public static function list(Db $db, Actor $actor, array $f, int $limit, int $offset, int $page): array
    {
        $actor->require('audit.view', 'Hanya Owner/Admin yang dapat melihat riwayat aktivitas.');
        $where = [];
        $params = [];
        if (!empty($f['group']) && isset(self::GROUPS[$f['group']])) {
            $where[] = 'action LIKE ?';
            $params[] = $f['group'] . '.%';
        }
        if (!empty($f['from']) && !empty($f['to'])) {
            [$a, $b] = Support::utcRange($f['from'], $f['to']);
            $where[] = 'created_at >= ? AND created_at < ?';
            array_push($params, $a, $b);
        }
        $sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $db->scalar("SELECT COUNT(*) FROM kb_audit_logs $sql", $params);
        $rows = $db->all("SELECT * FROM kb_audit_logs $sql ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);

        return [
            'items' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'], 'action' => (string) $a['action'], 'label' => self::LABELS[$a['action']] ?? (string) $a['action'],
                'actor_name' => $a['actor_name'], 'target_label' => $a['target_label'], 'created_at' => (string) $a['created_at'],
                'context' => $a['context'] !== null ? json_decode((string) $a['context'], true) : null,
            ], $rows),
            'groups' => self::GROUPS,
            'total' => $total, 'page' => $page, 'per_page' => $limit,
        ];
    }
}
