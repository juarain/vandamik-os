<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Auth\Actor;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Outlet;
use VanDamik\Kontrak\Core\Support;

/** Readable history (ct_audit_logs). An Admin only sees what belongs to their own outlets, plus general settings. */
final class Activity
{
    public const LABELS = [
        'contract.created' => 'Membuat draft kontrak', 'contract.updated' => 'Mengubah draft', 'contract.issued' => 'Menerbitkan kontrak dan membuat link', 'contract.withdrawn' => 'Menarik kontrak menjadi draft',
        'contract.cancelled' => 'Membatalkan kontrak', 'contract.expired' => 'Link kedaluwarsa', 'contract.signed' => 'Menandatangani kontrak, PDF final dibuat', 'contract.downloaded' => 'Mengunduh PDF kontrak',
        'contract.revision_made' => 'Membuat revisi', 'link.opened' => 'Membuka link', 'link.renewed' => 'Membuat ulang link', 'link.disabled' => 'Menonaktifkan link', 'link.copied' => 'Menyalin link',
        'data.submitted' => 'Mengirim data pribadi', 'data.reopened' => 'Membuka lagi isian data', 'data.returned' => 'Meminta data diperbaiki', 'document.offered' => 'Naskah siap ditandatangani',
        'identity.uploaded' => 'Mengunggah foto identitas', 'identity.viewed' => 'Melihat foto identitas', 'identity.number_viewed' => 'Melihat NIK lengkap', 'identity.purged' => 'Menghapus data identitas',
        'settings.company' => 'Mengubah data perusahaan', 'settings.rules' => 'Mengubah aturan kontrak', 'settings.logo' => 'Mengubah logo', 'signature.added' => 'Mengganti tanda tangan perusahaan', 'signature.chosen' => 'Memakai lagi tanda tangan versi lama',
        'template.created' => 'Membuat template', 'template.updated' => 'Mengubah template', 'template.activated' => 'Mengaktifkan template', 'template.deactivated' => 'Menonaktifkan template',
        'outlet.profile' => 'Mengubah data cabang', 'outlet.created' => 'Menambah cabang', 'outlet.renamed' => 'Mengganti nama cabang', 'outlet.activated' => 'Mengaktifkan cabang', 'outlet.deactivated' => 'Menonaktifkan cabang',
    ];
    public const GROUPS = ['contract' => 'Kontrak', 'settings' => 'Pengaturan', 'template' => 'Template', 'outlet' => 'Cabang', 'signature' => 'Tanda tangan perusahaan'];

    public static function list(Db $db, Actor $actor, array $f, int $limit, int $offset, int $page): array
    {
        $actor->require('audit.view', 'Hanya Owner/Admin yang dapat melihat riwayat aktivitas.');
        $ids = array_map(static fn (array $o): int => (int) $o['id'], array_filter(Outlet::every(), static fn (array $o): bool => Outlet::permits((int) $o['id'])));
        $where = ['(outlet_id IS NULL OR outlet_id IN (' . (implode(',', $ids) ?: '0') . '))'];
        $params = [];
        if (!empty($f['contract_id'])) {
            $where[] = "target_type = 'contract' AND target_id = ?";
            $params[] = (int) $f['contract_id'];
        } elseif (!empty($f['group']) && isset(self::GROUPS[$f['group']])) {
            $where[] = 'target_type = ?';
            $params[] = $f['group'];
        }
        if (!empty($f['from']) && !empty($f['to'])) {
            [$a, $b] = Support::utcRange($f['from'], $f['to']);
            $where[] = 'created_at >= ? AND created_at < ?';
            array_push($params, $a, $b);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);

        return [
            'items' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'], 'action' => (string) $a['action'], 'label' => self::LABELS[$a['action']] ?? (string) $a['action'], 'actor_type' => (string) $a['actor_type'], 'actor_name' => $a['actor_name'],
                'target_type' => $a['target_type'], 'target_id' => $a['target_id'] !== null ? (int) $a['target_id'] : null, 'target_label' => $a['target_label'],
                'from_status' => $a['from_status'] !== null ? Flow::LABELS[$a['from_status']] ?? null : null, 'to_status' => $a['to_status'] !== null ? Flow::LABELS[$a['to_status']] ?? null : null,
                'context' => $a['context'] !== null ? json_decode((string) $a['context'], true) : null, 'ip' => $a['ip_address'], 'created_at' => (string) $a['created_at'],
            ], $db->all("SELECT * FROM ct_audit_logs $sql ORDER BY id DESC LIMIT $limit OFFSET $offset", $params)),
            'groups' => self::GROUPS, 'total' => (int) $db->scalar("SELECT COUNT(*) FROM ct_audit_logs $sql", $params), 'page' => $page, 'per_page' => $limit,
        ];
    }
}
