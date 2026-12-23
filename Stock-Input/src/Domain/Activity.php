<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Outlet;
use VanDamik\StockInput\Core\Support;

/** Readable activity log (stockin_audit_logs) with filters. */
final class Activity
{
    public const LABELS = [
        'delivery.started' => 'Mulai cek barang datang',
        'delivery.submitted' => 'Kirim hasil cek barang',
        'delivery.resubmitted' => 'Kirim ulang hasil cek barang',
        'delivery.approved' => 'Setujui barang datang',
        'delivery.rejected' => 'Minta cek ulang barang',
        'delivery.cancelled' => 'Batalkan pengecekan barang',
        'count.started' => 'Mulai hitung stok',
        'count.submitted' => 'Kirim hitungan stok',
        'count.resubmitted' => 'Kirim ulang hitungan stok',
        'count.approved' => 'Setujui hitungan stok',
        'count.rejected' => 'Minta hitung ulang stok',
        'report.created' => 'Lapor stok',
        'report.corrected' => 'Koreksi laporan barang rusak',
        'report.cancelled' => 'Batalkan laporan stok',
        'report.cost_set' => 'Isi harga barang rusak',
        'report.done' => 'Laporan stok selesai ditangani',
        'item.added' => 'Tambah bahan yang dihitung',
        'item.updated' => 'Ubah bahan yang dihitung',
        'item.removed' => 'Hapus bahan dari daftar hitung',
        'item.example_set' => 'Ganti contoh foto bahan',
        'settings.updated' => 'Ubah aturan',
    ];
    public const GROUPS = ['delivery' => 'Barang datang', 'count' => 'Hitung stok', 'report' => 'Lapor stok', 'item' => 'Daftar hitung', 'settings' => 'Pengaturan'];

    public static function list(Db $db, Actor $actor, array $f, int $limit, int $offset, int $page): array
    {
        $actor->require('audit.view', 'Hanya Owner/Admin yang dapat melihat riwayat aktivitas.');
        $where = ['(outlet_id IS NULL OR ' . Outlet::sql() . ')'];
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
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $db->scalar("SELECT COUNT(*) FROM stockin_audit_logs $sql", $params);
        $rows = $db->all("SELECT * FROM stockin_audit_logs $sql ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);

        return [
            'items' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'], 'action' => (string) $a['action'], 'label' => self::LABELS[$a['action']] ?? (string) $a['action'],
                'actor_name' => $a['actor_name'], 'target_label' => $a['target_label'], 'outlet_name' => Outlet::name($a['outlet_id']), 'created_at' => (string) $a['created_at'],
                'context' => $a['context'] !== null ? json_decode((string) $a['context'], true) : null,
            ], $rows),
            'groups' => self::GROUPS,
            'total' => $total, 'page' => $page, 'per_page' => $limit,
        ];
    }
}
