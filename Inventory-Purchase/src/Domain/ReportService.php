<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Outlet;
use VanDamik\Inventory\Core\Support;
use VanDamik\Inventory\Core\Xlsx;

/** Purchase & stock reports (Admin/Owner) and the audit log. */
final class ReportService
{
    private const COMMITTED = "('approved','partially_received','received')";

    public function __construct(private readonly Db $db, private readonly Actor $actor)
    {
    }

    /** @return array<string, mixed> */
    public function purchases(string $from, string $to, string $group): array
    {
        $this->actor->require('reports.view', 'Anda tidak memiliki izin melihat laporan.');
        $this->guardRange($from, $to);

        $totals = $this->db->one(
            'SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(extra_cost), 0) AS extra, COALESCE(SUM(discount), 0) AS discount
             FROM inventory_purchases WHERE ' . Outlet::sql() . ' AND status IN ' . self::COMMITTED . ' AND purchase_date BETWEEN ? AND ?',
            [$from, $to]
        );
        $byStatus = [];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM inventory_purchases WHERE ' . Outlet::sql() . ' AND purchase_date BETWEEN ? AND ? GROUP BY status', [$from, $to]) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }

        $rows = match ($group) {
            'item' => array_map(static fn (array $r): array => [
                'label' => $r['item_name'],
                'unit' => $r['base_unit_code'],
                'qty_base' => Decimal::trim((string) $r['qty_base']),
                'qty_received_base' => Decimal::trim((string) $r['qty_received']),
                'count' => (int) $r['n'],
                'total' => Decimal::trim((string) $r['total']),
                'avg_price_per_base' => Decimal::isPositive((string) $r['qty_base']) ? Decimal::trim(Decimal::div((string) $r['total'], (string) $r['qty_base'], 2)) : null,
            ], $this->db->all(
                'SELECT pi.item_id, MAX(pi.item_name) AS item_name, MAX(pi.base_unit_code) AS base_unit_code, COUNT(*) AS n,
                        SUM(pi.qty_base) AS qty_base, SUM(pi.qty_received_base) AS qty_received, SUM(pi.subtotal) AS total
                 FROM inventory_purchase_items pi JOIN inventory_purchases p ON p.id = pi.purchase_id
                 WHERE ' . Outlet::sql('p.outlet_id') . ' AND p.status IN ' . self::COMMITTED . ' AND p.purchase_date BETWEEN ? AND ?
                 GROUP BY pi.item_id ORDER BY total DESC',
                [$from, $to]
            )),
            'day' => array_map(static fn (array $r): array => [
                'label' => $r['purchase_date'],
                'count' => (int) $r['n'],
                'total' => Decimal::trim((string) $r['total']),
            ], $this->db->all(
                'SELECT purchase_date, COUNT(*) AS n, SUM(total) AS total FROM inventory_purchases
                 WHERE ' . Outlet::sql() . ' AND status IN ' . self::COMMITTED . ' AND purchase_date BETWEEN ? AND ? GROUP BY purchase_date ORDER BY purchase_date',
                [$from, $to]
            )),
            default => array_map(static fn (array $r): array => [
                'label' => $r['seller'],
                'count' => (int) $r['n'],
                'total' => Decimal::trim((string) $r['total']),
            ], $this->db->all(
                'SELECT COALESCE(supplier_name, CONCAT(store_name, \' (toko)\'), \'—\') AS seller, COUNT(*) AS n, SUM(total) AS total
                 FROM inventory_purchases WHERE ' . Outlet::sql() . ' AND status IN ' . self::COMMITTED . ' AND purchase_date BETWEEN ? AND ?
                 GROUP BY seller ORDER BY total DESC',
                [$from, $to]
            )),
        };

        return [
            'from' => $from,
            'to' => $to,
            'group' => $group,
            'count' => (int) $totals['n'],
            'total' => Decimal::trim((string) $totals['total']),
            'extra_cost' => Decimal::trim((string) $totals['extra']),
            'discount' => Decimal::trim((string) $totals['discount']),
            'by_status' => $byStatus,
            'rows' => $rows,
        ];
    }

    /** Stock card per item for a period: opening, in, out, closing — all from the ledger. */
    public function movements(string $from, string $to, ?int $itemId): array
    {
        $this->actor->require('reports.view', 'Anda tidak memiliki izin melihat laporan.');
        $this->guardRange($from, $to);
        [$start, $end] = Support::utcRange($from, $to);

        $where = $itemId !== null ? 'WHERE i.id = ?' : "WHERE i.status = 'active' OR EXISTS (SELECT 1 FROM inventory_stock_movements x WHERE " . Outlet::sql('x.outlet_id') . " AND x.item_id = i.id AND x.created_at >= ? AND x.created_at < ?)";
        $params = $itemId !== null ? [$itemId] : [$start, $end];
        $items = $this->db->all(
            "SELECT i.id, i.name, u.code AS unit FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id $where ORDER BY i.name",
            $params
        );

        $sums = [];
        foreach ($this->db->all(
            "SELECT item_id,
                    SUM(CASE WHEN qty_change > 0 THEN qty_change ELSE 0 END) AS qty_in,
                    SUM(CASE WHEN qty_change < 0 THEN -qty_change ELSE 0 END) AS qty_out,
                    SUM(CASE WHEN movement_type = 'purchase_in' THEN qty_change WHEN movement_type = 'receipt_reversal' THEN qty_change ELSE 0 END) AS purchased,
                    SUM(CASE WHEN movement_type IN ('sale_out','sale_reversal') THEN -qty_change ELSE 0 END) AS sold,
                    SUM(CASE WHEN movement_type IN ('adjustment_in','adjustment_out','opening') THEN qty_change ELSE 0 END) AS adjusted
             FROM inventory_stock_movements WHERE " . Outlet::sql() . " AND created_at >= ? AND created_at < ? GROUP BY item_id",
            [$start, $end]
        ) as $r) {
            $sums[(int) $r['item_id']] = $r;
        }
        $opening = [];
        foreach ($this->db->all(
            'SELECT m.item_id, SUM(m.balance_after) AS balance_after FROM inventory_stock_movements m
             JOIN (SELECT MAX(id) AS id FROM inventory_stock_movements WHERE ' . Outlet::sql() . ' AND created_at < ? GROUP BY outlet_id, item_id) last ON last.id = m.id
             GROUP BY m.item_id',
            [$start]
        ) as $r) {
            $opening[(int) $r['item_id']] = (string) $r['balance_after'];
        }

        $rows = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $s = $sums[$id] ?? null;
            $open = $opening[$id] ?? '0';
            $in = $s ? (string) $s['qty_in'] : '0';
            $out = $s ? (string) $s['qty_out'] : '0';
            $rows[] = [
                'item_id' => $id,
                'name' => $item['name'],
                'unit' => $item['unit'],
                'opening' => Decimal::trim(Decimal::round($open, 4)),
                'in' => Decimal::trim(Decimal::round($in, 4)),
                'out' => Decimal::trim(Decimal::round($out, 4)),
                'purchased' => Decimal::trim(Decimal::round($s ? (string) $s['purchased'] : '0', 4)),
                'sold' => Decimal::trim(Decimal::round($s ? (string) $s['sold'] : '0', 4)),
                'adjusted' => Decimal::trim(Decimal::round($s ? (string) $s['adjusted'] : '0', 4)),
                'closing' => Decimal::trim(Decimal::sub(Decimal::add($open, $in, 4), $out, 4)),
            ];
        }

        $detail = null;
        if ($itemId !== null) {
            $detail = array_map(static fn (array $m): array => [
                'at' => $m['created_at'],
                'type' => $m['movement_type'],
                'outlet_name' => Outlet::name($m['outlet_id']),
                'qty_change' => Decimal::trim((string) $m['qty_change']),
                'balance_after' => Decimal::trim((string) $m['balance_after']),
                'source_module' => $m['source_module'],
                'source_type' => $m['source_type'],
                'source_ref' => $m['source_ref'],
                'reason' => $m['reason'],
                'by' => $m['created_by_name'],
            ], $this->db->all(
                'SELECT * FROM inventory_stock_movements WHERE ' . Outlet::sql() . ' AND item_id = ? AND created_at >= ? AND created_at < ? ORDER BY id LIMIT 2000',
                [$itemId, $start, $end]
            ));
        }

        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'detail' => $detail];
    }

    /** @return array{content: string, type: string, ext: string} */
    public function export(string $kind, string $from, string $to, string $group, ?int $itemId): array
    {
        if ($kind === 'movements') {
            $data = $this->movements($from, $to, $itemId);
            $sheets = ['Kartu Stok' => [
                'headers' => ['Bahan', 'Satuan', 'Stok Awal', 'Masuk', 'Keluar', 'Dari Pembelian', 'Terjual (POS)', 'Penyesuaian', 'Stok Akhir'],
                'rows' => array_map(static fn (array $r): array => [$r['name'], $r['unit'], $r['opening'], $r['in'], $r['out'], $r['purchased'], $r['sold'], $r['adjusted'], $r['closing']], $data['rows']),
                'numeric' => [2, 3, 4, 5, 6, 7, 8],
            ]];
            if ($data['detail'] !== null) {
                $sheets['Rincian'] = [
                    'headers' => ['Waktu (UTC)', 'Jenis', 'Perubahan', 'Saldo', 'Modul', 'Referensi', 'Alasan', 'Oleh', 'Cabang'],
                    'rows' => array_map(static fn (array $m): array => [$m['at'], $m['type'], $m['qty_change'], $m['balance_after'], $m['source_module'], $m['source_ref'], $m['reason'], $m['by'], $m['outlet_name']], $data['detail']),
                    'numeric' => [2, 3],
                ];
            }

            return Xlsx::build($sheets);
        }

        $data = $this->purchases($from, $to, $group);
        $list = $this->db->all(
            'SELECT p.outlet_id, p.purchase_no, p.purchase_date, COALESCE(p.supplier_name, p.store_name) AS seller, p.invoice_no, p.status,
                    pi.item_name, pi.qty, pi.unit_label, pi.qty_base, pi.base_unit_code, pi.unit_price, pi.subtotal, pi.qty_received_base, p.created_by_name
             FROM inventory_purchases p JOIN inventory_purchase_items pi ON pi.purchase_id = p.id
             WHERE ' . Outlet::sql('p.outlet_id') . ' AND p.purchase_date BETWEEN ? AND ? AND p.status NOT IN (\'draft\')
             ORDER BY p.purchase_date, p.id, pi.line_no',
            [$from, $to]
        );
        $headers = match ($group) {
            'item' => ['Bahan', 'Satuan', 'Jumlah Dibeli', 'Jumlah Diterima', 'Jumlah Baris', 'Total (Rp)', 'Rata-rata Harga/Satuan'],
            'day' => ['Tanggal', 'Jumlah Pembelian', 'Total (Rp)'],
            default => ['Supplier/Toko', 'Jumlah Pembelian', 'Total (Rp)'],
        };
        $rows = array_map(static fn (array $r): array => $group === 'item'
            ? [$r['label'], $r['unit'], $r['qty_base'], $r['qty_received_base'], $r['count'], $r['total'], $r['avg_price_per_base']]
            : [$r['label'], $r['count'], $r['total']], $data['rows']);

        return Xlsx::build([
            'Ringkasan' => ['headers' => $headers, 'rows' => $rows, 'numeric' => $group === 'item' ? [2, 3, 4, 5, 6] : [1, 2]],
            'Rincian Pembelian' => [
                'headers' => ['No. Pembelian', 'Tanggal', 'Supplier/Toko', 'No. Nota', 'Status', 'Bahan', 'Jumlah', 'Satuan', 'Jumlah (Satuan Dasar)', 'Satuan Dasar', 'Harga Satuan', 'Subtotal', 'Sudah Diterima', 'Diinput oleh', 'Cabang'],
                'rows' => array_map(static fn (array $r): array => [
                    $r['purchase_no'], $r['purchase_date'], $r['seller'], $r['invoice_no'], PurchaseService::STATUS_LABELS[$r['status']] ?? $r['status'],
                    $r['item_name'], Decimal::trim((string) $r['qty']), $r['unit_label'], Decimal::trim((string) $r['qty_base']), $r['base_unit_code'],
                    Decimal::trim((string) $r['unit_price']), Decimal::trim((string) $r['subtotal']), Decimal::trim((string) $r['qty_received_base']), $r['created_by_name'], Outlet::name($r['outlet_id']),
                ], $list),
                'numeric' => [6, 8, 10, 11, 12],
            ],
        ]);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function audit(?string $action, int $limit, int $offset): array
    {
        $this->actor->require('audit.view', 'Anda tidak memiliki izin melihat log audit.');
        $where = 'WHERE (outlet_id IS NULL OR ' . Outlet::sql() . ')' . ($action !== null ? ' AND action LIKE ?' : '');
        $params = $action !== null ? [addcslashes($action, '%_\\') . '%'] : [];
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_audit_logs $where", $params);
        $rows = $this->db->all("SELECT * FROM inventory_audit_logs $where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);

        return ['total' => $total, 'items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'action' => $r['action'],
            'actor' => $r['actor_name'],
            'target_type' => $r['target_type'],
            'target_id' => $r['target_id'],
            'target' => $r['target_label'],
            'context' => $r['context'] !== null ? json_decode((string) $r['context'], true) : null,
            'ip' => $r['ip_address'],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'at' => $r['created_at'],
        ], $rows)];
    }

    private function guardRange(string $from, string $to): void
    {
        if ($from > $to) {
            throw ApiException::validation(['from' => 'Tanggal awal harus sebelum tanggal akhir.']);
        }
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 400) {
            throw ApiException::validation(['to' => 'Rentang laporan maksimal 400 hari.']);
        }
    }
}
