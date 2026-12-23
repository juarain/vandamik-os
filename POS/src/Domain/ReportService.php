<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Support;
use VanDamik\Pos\Core\Xlsx;

/**
 * Dashboard and sales reports of the chosen outlet(s). Only PAID transactions count as sales, on their business date.
 * Voided transactions are listed separately; nothing is ever deleted.
 */
final class ReportService
{
    public const GROUPS = ['day', 'week', 'month', 'product', 'category', 'variant', 'addon', 'payment', 'order_type', 'cashier'];

    public function __construct(private readonly Db $db, private readonly Actor $actor)
    {
    }

    /** @return array<string, mixed> */
    public function dashboard(): array
    {
        $this->actor->require('reports.view', 'Anda tidak memiliki izin melihat dashboard.');
        $today = Support::today();
        $p = [$today, $today];
        $paid = "t.status = 'paid' AND t.business_date BETWEEN ? AND ? AND " . Outlet::sql('t.outlet_id');
        $here = Outlet::sql();

        $totals = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(discount_amount), 0) AS discount,
                    COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN total ELSE 0 END), 0) AS cash,
                    COALESCE(SUM(CASE WHEN payment_method = 'qris' THEN total ELSE 0 END), 0) AS qris
             FROM pos_transactions t WHERE $paid",
            $p
        );
        $top = fn (string $sql): array => $this->db->all($sql, $p);
        $names = PaymentMethods::names($this->db);
        $byMethod = array_map(static fn (array $r): array => [
            'code' => (string) $r['payment_method'],
            'name' => $names[$r['payment_method']] ?? (string) $r['payment_method'],
            'total' => Decimal::trim((string) $r['total']),
            'count' => (int) $r['n'],
        ], $this->db->all(
            "SELECT payment_method, SUM(total) AS total, COUNT(*) AS n FROM pos_transactions t WHERE $paid
             GROUP BY payment_method ORDER BY payment_method = 'cash' DESC, payment_method = 'qris' DESC, total DESC",
            $p
        ));
        $cashEntries = ['cash_in' => '0', 'expense' => '0', 'deposit' => '0'];
        foreach ($this->db->all("SELECT entry_type, SUM(amount) AS s FROM pos_shift_cash_entries WHERE business_date BETWEEN ? AND ? AND $here GROUP BY entry_type", $p) as $r) {
            $cashEntries[$r['entry_type']] = Decimal::trim((string) $r['s']);
        }
        $byType = [];
        foreach ($this->db->all("SELECT order_type, COUNT(*) AS n, SUM(total) AS total FROM pos_transactions t WHERE $paid GROUP BY order_type", $p) as $r) {
            $key = $r['order_type'] ?? 'none';
            $byType[] = ['type' => $key, 'label' => TransactionService::ORDER_TYPES[$key] ?? 'Belum dipilih', 'count' => (int) $r['n'], 'total' => Decimal::trim((string) $r['total'])];
        }

        return [
            'date' => $today,
            'sales' => Decimal::trim((string) $totals['total']),
            'transactions' => (int) $totals['n'],
            'cash' => Decimal::trim((string) $totals['cash']),
            'qris' => Decimal::trim((string) $totals['qris']),
            'other' => Decimal::trim(Decimal::sub(Decimal::sub((string) $totals['total'], (string) $totals['cash'], 2), (string) $totals['qris'], 2)),
            'by_method' => $byMethod,
            'by_order_type' => $byType,
            'cash_entries' => ['income' => $cashEntries['cash_in'], 'expense' => $cashEntries['expense'], 'deposit' => $cashEntries['deposit']],
            'discount' => Decimal::trim((string) $totals['discount']),
            'pending_qris' => (int) $this->db->scalar("SELECT COUNT(*) FROM pos_transactions WHERE status = 'pending_payment' AND $here"),
            'open_shifts' => array_map(static fn (array $s): array => ['id' => (int) $s['id'], 'cashier' => $s['cashier_name'], 'outlet_name' => Outlet::name($s['outlet_id']), 'business_date' => $s['business_date'], 'opened_at' => $s['opened_at']],
                $this->db->all("SELECT id, outlet_id, business_date, cashier_name, opened_at FROM pos_shifts WHERE status = 'open' AND $here ORDER BY opened_at")),
            'top_products' => array_map(static fn (array $r): array => ['name' => $r['name'], 'qty' => (int) $r['qty'], 'total' => Decimal::trim((string) $r['total'])], $top(
                "SELECT MAX(i.product_name) AS name, SUM(i.qty) AS qty, SUM(i.line_total) AS total FROM pos_transaction_items i JOIN pos_transactions t ON t.id = i.transaction_id
                 WHERE $paid GROUP BY i.product_id ORDER BY qty DESC LIMIT 5"
            )),
            'top_variants' => array_map(static fn (array $r): array => ['name' => $r['name'], 'qty' => (int) $r['qty']], $top(
                "SELECT CONCAT(MAX(i.product_name), ' — ', MAX(i.variant_name)) AS name, SUM(i.qty) AS qty FROM pos_transaction_items i JOIN pos_transactions t ON t.id = i.transaction_id
                 WHERE $paid AND i.variant_id IS NOT NULL GROUP BY i.variant_id ORDER BY qty DESC LIMIT 5"
            )),
            'top_addons' => array_map(static fn (array $r): array => ['name' => $r['name'], 'qty' => (int) $r['qty']], $top(
                "SELECT MAX(a.addon_name) AS name, SUM(a.qty * i.qty) AS qty FROM pos_transaction_item_addons a
                 JOIN pos_transaction_items i ON i.id = a.transaction_item_id JOIN pos_transactions t ON t.id = i.transaction_id
                 WHERE $paid GROUP BY a.addon_id ORDER BY qty DESC LIMIT 5"
            )),
            'low_stock' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'name' => $r['name'], 'unit' => $r['unit'], 'on_hand' => Decimal::trim((string) $r['on_hand']),
                'min_stock' => Decimal::trim((string) $r['min_stock']), 'status' => Decimal::isPositive((string) $r['on_hand']) ? 'low' : 'out',
            ], $this->db->all(
                "SELECT i.id, i.name, i.min_stock, u.code AS unit, COALESCE(b.on_hand, 0) AS on_hand FROM inventory_items i
                 JOIN inventory_units u ON u.id = i.base_unit_id LEFT JOIN " . Outlet::stock() . " b ON b.item_id = i.id
                 WHERE i.status = 'active' AND (COALESCE(b.on_hand, 0) <= 0 OR (i.min_stock > 0 AND COALESCE(b.on_hand, 0) <= i.min_stock))
                 ORDER BY COALESCE(b.on_hand, 0) > 0, COALESCE(b.on_hand, 0) / NULLIF(i.min_stock, 0) LIMIT 8"
            )),
            'recent' => array_map(static fn (array $t): array => TransactionService::summary($t, $names), $this->db->all("SELECT * FROM pos_transactions WHERE $here ORDER BY id DESC LIMIT 8")),
        ];
    }

    /** @return array<string, mixed> */
    public function sales(string $from, string $to, string $group): array
    {
        $this->actor->require('reports.view', 'Anda tidak memiliki izin melihat laporan.');
        $this->guardRange($from, $to);
        [$start, $end] = Support::utcRange($from, $to);
        $p = [$from, $to];
        $paid = "t.status = 'paid' AND t.business_date BETWEEN ? AND ? AND " . Outlet::sql('t.outlet_id');
        $local = 't.business_date';

        $totals = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(subtotal), 0) AS gross, COALESCE(SUM(discount_amount), 0) AS discount, COALESCE(SUM(total), 0) AS net
             FROM pos_transactions t WHERE $paid",
            $p
        );
        $voided = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS total FROM pos_transactions t WHERE t.status = 'voided' AND t.voided_at >= ? AND t.voided_at < ? AND " . Outlet::sql('t.outlet_id'),
            [$start, $end]
        );

        $rows = match ($group) {
            'day', 'week', 'month' => $this->db->all(
                'SELECT ' . match ($group) {
                    'day' => "DATE_FORMAT($local, '%Y-%m-%d')",
                    'week' => "CONCAT(DATE_FORMAT(DATE_SUB(DATE($local), INTERVAL WEEKDAY($local) DAY), '%Y-%m-%d'))",
                    default => "DATE_FORMAT($local, '%Y-%m')",
                } . " AS label, COUNT(*) AS n, SUM(t.subtotal) AS gross, SUM(t.discount_amount) AS discount, SUM(t.total) AS net
                 FROM pos_transactions t WHERE $paid GROUP BY label ORDER BY label",
                $p
            ),
            'product' => $this->db->all(
                "SELECT MAX(i.product_name) AS label, SUM(i.qty) AS qty, COUNT(DISTINCT t.id) AS n, SUM(i.line_total) AS gross
                 FROM pos_transaction_items i JOIN pos_transactions t ON t.id = i.transaction_id WHERE $paid GROUP BY i.product_id ORDER BY gross DESC",
                $p
            ),
            'category' => $this->db->all(
                "SELECT COALESCE(i.category_name, 'Tanpa kategori') AS label, SUM(i.qty) AS qty, COUNT(DISTINCT t.id) AS n, SUM(i.line_total) AS gross
                 FROM pos_transaction_items i JOIN pos_transactions t ON t.id = i.transaction_id WHERE $paid GROUP BY label ORDER BY gross DESC",
                $p
            ),
            'variant' => $this->db->all(
                "SELECT CONCAT(MAX(i.product_name), COALESCE(CONCAT(' — ', MAX(i.variant_name)), '')) AS label, SUM(i.qty) AS qty, COUNT(DISTINCT t.id) AS n, SUM(i.line_total) AS gross
                 FROM pos_transaction_items i JOIN pos_transactions t ON t.id = i.transaction_id WHERE $paid GROUP BY i.product_id, i.variant_id ORDER BY gross DESC",
                $p
            ),
            'addon' => $this->db->all(
                "SELECT CONCAT(MAX(a.group_name), ' / ', MAX(a.addon_name)) AS label, SUM(a.qty * i.qty) AS qty, COUNT(DISTINCT t.id) AS n, SUM(a.unit_price * a.qty * i.qty) AS gross
                 FROM pos_transaction_item_addons a JOIN pos_transaction_items i ON i.id = a.transaction_item_id JOIN pos_transactions t ON t.id = i.transaction_id
                 WHERE $paid GROUP BY a.addon_id ORDER BY qty DESC",
                $p
            ),
            'payment' => array_map(function (array $r): array {
                $r['label'] = PaymentMethods::names($this->db)[$r['label']] ?? $r['label'];

                return $r;
            }, $this->db->all(
                "SELECT t.payment_method AS label, COUNT(*) AS n,
                        SUM(t.subtotal) AS gross, SUM(t.discount_amount) AS discount, SUM(t.total) AS net
                 FROM pos_transactions t WHERE $paid GROUP BY t.payment_method ORDER BY net DESC",
                $p
            )),
            'order_type' => array_map(static function (array $r): array {
                $r['label'] = TransactionService::ORDER_TYPES[$r['label'] ?? ''] ?? 'Belum dipilih';

                return $r;
            }, $this->db->all(
                "SELECT t.order_type AS label, COUNT(*) AS n,
                        SUM(t.subtotal) AS gross, SUM(t.discount_amount) AS discount, SUM(t.total) AS net
                 FROM pos_transactions t WHERE $paid GROUP BY t.order_type ORDER BY net DESC",
                $p
            )),
            'cashier' => $this->db->all(
                "SELECT MAX(t.cashier_name) AS label, COUNT(*) AS n, SUM(t.subtotal) AS gross, SUM(t.discount_amount) AS discount, SUM(t.total) AS net
                 FROM pos_transactions t WHERE $paid GROUP BY t.cashier_id ORDER BY net DESC",
                $p
            ),
            default => throw ApiException::validation(['group' => 'Pengelompokan tidak dikenal.']),
        };

        return [
            'from' => $from,
            'to' => $to,
            'outlet_name' => Outlet::isAll() ? 'Semua cabang' : Outlet::name(Outlet::current()['id']),
            'group' => $group,
            'transactions' => (int) $totals['n'],
            'gross' => Decimal::trim((string) $totals['gross']),
            'discount' => Decimal::trim((string) $totals['discount']),
            'net' => Decimal::trim((string) $totals['net']),
            'average' => (int) $totals['n'] > 0 ? Decimal::trim(Decimal::div((string) $totals['net'], (string) $totals['n'], 0)) : '0',
            'voided_count' => (int) $voided['n'],
            'voided_total' => Decimal::trim((string) $voided['total']),
            'rows' => array_map(static fn (array $r): array => [
                'label' => (string) $r['label'],
                'qty' => isset($r['qty']) ? Decimal::trim((string) $r['qty']) : null,
                'count' => (int) $r['n'],
                'gross' => Decimal::trim((string) $r['gross']),
                'discount' => isset($r['discount']) ? Decimal::trim((string) $r['discount']) : null,
                'net' => isset($r['net']) ? Decimal::trim((string) $r['net']) : null,
            ], $rows),
        ];
    }

    /** @return array{content: string, type: string, ext: string} */
    public function export(string $from, string $to, string $group): array
    {
        $data = $this->sales($from, $to, $group);
        $timeGroup = in_array($group, ['day', 'week', 'month', 'payment', 'order_type', 'cashier'], true);
        $summary = [
            'headers' => $timeGroup ? ['Kelompok', 'Transaksi', 'Bruto (Rp)', 'Diskon (Rp)', 'Neto (Rp)'] : ['Kelompok', 'Jumlah Terjual', 'Transaksi', 'Penjualan (Rp)'],
            'rows' => array_map(static fn (array $r): array => $timeGroup ? [$r['label'], $r['count'], $r['gross'], $r['discount'], $r['net']] : [$r['label'], $r['qty'], $r['count'], $r['gross']], $data['rows']),
            'numeric' => $timeGroup ? [1, 2, 3, 4] : [1, 2, 3],
        ];
        $summary['rows'][] = $timeGroup ? ['TOTAL', $data['transactions'], $data['gross'], $data['discount'], $data['net']] : ['TOTAL (neto setelah diskon)', null, $data['transactions'], $data['net']];

        $tz = Support::sqlOffset();
        $detail = $this->db->all(
            "SELECT t.outlet_id, t.business_date, t.txn_no, DATE_FORMAT(CONVERT_TZ(t.paid_at, '+00:00', '$tz'), '%Y-%m-%d %H:%i') AS paid_local, t.cashier_name, t.payment_method, t.channel, t.order_type,
                    i.product_name, i.variant_name, i.qty, i.unit_price, i.addons_per_unit, i.line_total, t.discount_amount, t.total,
                    (SELECT GROUP_CONCAT(CONCAT(a.addon_name, IF(a.qty > 1, CONCAT(' x', a.qty), '')) SEPARATOR ', ') FROM pos_transaction_item_addons a WHERE a.transaction_item_id = i.id) AS addons
             FROM pos_transactions t JOIN pos_transaction_items i ON i.transaction_id = t.id
             WHERE t.status = 'paid' AND t.business_date BETWEEN ? AND ? AND " . Outlet::sql('t.outlet_id') . ' ORDER BY t.id, i.line_no',
            [$from, $to]
        );

        $names = PaymentMethods::names($this->db);

        return Xlsx::build([
            'Ringkasan' => $summary,
            'Rincian Item' => [
                'headers' => ['No. Transaksi', 'Cabang', 'Tanggal Operasional', 'Waktu Bayar', 'Kasir', 'Metode', 'Jenis Pesanan', 'Sumber', 'Produk', 'Variasi', 'Add-on', 'Jumlah', 'Harga', 'Add-on/porsi', 'Subtotal Baris', 'Diskon Transaksi', 'Total Transaksi'],
                'rows' => array_map(static fn (array $r): array => [
                    $r['txn_no'], Outlet::name($r['outlet_id']), $r['business_date'], $r['paid_local'], $r['cashier_name'], $names[$r['payment_method']] ?? $r['payment_method'],
                    TransactionService::ORDER_TYPES[$r['order_type'] ?? ''] ?? '-', $r['channel'] === 'manual' ? 'Manual' : 'Kasir',
                    $r['product_name'], $r['variant_name'], $r['addons'], (int) $r['qty'], Decimal::trim((string) $r['unit_price']), Decimal::trim((string) $r['addons_per_unit']),
                    Decimal::trim((string) $r['line_total']), Decimal::trim((string) $r['discount_amount']), Decimal::trim((string) $r['total']),
                ], $detail),
                'numeric' => [11, 12, 13, 14, 15, 16],
            ],
        ]);
    }

    /**
     * Cash that came in or went out of the drawers outside sales (pemasukan, pengeluaran,
     * setoran), by the time it was recorded, with totals per type and per category.
     *
     * @return array<string, mixed>
     */
    public function cash(string $from, string $to, ?string $type, ?int $categoryId, int $limit, int $offset): array
    {
        $this->actor->require('reports.view', 'Anda tidak memiliki izin melihat laporan.');
        $this->guardRange($from, $to);
        [$where, $params] = $this->cashFilter($from, $to, $type, $categoryId);

        $totals = ['cash_in' => '0', 'expense' => '0', 'deposit' => '0'];
        $counts = ['cash_in' => 0, 'expense' => 0, 'deposit' => 0];
        foreach ($this->db->all("SELECT e.entry_type, SUM(e.amount) AS s, COUNT(*) AS n FROM pos_shift_cash_entries e WHERE $where GROUP BY e.entry_type", $params) as $r) {
            $totals[$r['entry_type']] = Decimal::trim((string) $r['s']);
            $counts[$r['entry_type']] = (int) $r['n'];
        }
        $byCategory = array_map(static fn (array $r): array => [
            'type' => $r['entry_type'],
            'type_label' => ShiftService::ENTRY_LABELS[$r['entry_type']] ?? $r['entry_type'],
            'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
            'category' => $r['name'] ?? ($r['entry_type'] === 'deposit' ? null : 'Tanpa kategori'),
            'total' => Decimal::trim((string) $r['s']),
            'count' => (int) $r['n'],
        ], $this->db->all(
            "SELECT e.entry_type, e.category_id, COALESCE(MAX(c.name), MAX(e.category_name)) AS name, SUM(e.amount) AS s, COUNT(*) AS n
             FROM pos_shift_cash_entries e LEFT JOIN pos_cash_categories c ON c.id = e.category_id
             WHERE $where GROUP BY e.entry_type, e.category_id ORDER BY FIELD(e.entry_type, 'cash_in', 'expense', 'deposit'), s DESC",
            $params
        ));
        $total = array_sum($counts);
        $rows = $this->db->all(
            "SELECT e.*, s.shift_no, s.cashier_name FROM pos_shift_cash_entries e JOIN pos_shifts s ON s.id = e.shift_id
             WHERE $where ORDER BY e.created_at DESC, e.id DESC LIMIT $limit OFFSET $offset",
            $params
        );

        return [
            'from' => $from,
            'to' => $to,
            'income' => $totals['cash_in'],
            'expense' => $totals['expense'],
            'deposit' => $totals['deposit'],
            'net' => Decimal::trim(Decimal::sub(Decimal::sub($totals['cash_in'], $totals['expense'], 2), $totals['deposit'], 2)),
            'by_category' => $byCategory,
            'total' => $total,
            'items' => array_map(static fn (array $e): array => ShiftService::entry($e) + ['shift_no' => $e['shift_no'], 'cashier_name' => $e['cashier_name']], $rows),
        ];
    }

    /** @return array{content: string, type: string, ext: string} */
    public function cashExport(string $from, string $to, ?string $type, ?int $categoryId): array
    {
        $data = $this->cash($from, $to, $type, $categoryId, 1, 0);
        [$where, $params] = $this->cashFilter($from, $to, $type, $categoryId);
        $tz = Support::sqlOffset();
        $rows = $this->db->all(
            "SELECT e.*, s.shift_no, s.cashier_name, DATE_FORMAT(CONVERT_TZ(e.created_at, '+00:00', '$tz'), '%Y-%m-%d %H:%i') AS at_local
             FROM pos_shift_cash_entries e JOIN pos_shifts s ON s.id = e.shift_id WHERE $where ORDER BY e.created_at, e.id",
            $params
        );
        $summary = array_map(static fn (array $r): array => [$r['type_label'], $r['category'] ?? '-', $r['count'], $r['total']], $data['by_category']);
        $summary[] = ['TOTAL PEMASUKAN', null, null, $data['income']];
        $summary[] = ['TOTAL PENGELUARAN', null, null, $data['expense']];
        $summary[] = ['TOTAL SETORAN', null, null, $data['deposit']];

        return Xlsx::build([
            'Ringkasan Kas' => ['headers' => ['Jenis', 'Kategori', 'Jumlah Catatan', 'Total (Rp)'], 'rows' => $summary, 'numeric' => [2, 3]],
            'Rincian Kas' => [
                'headers' => ['Cabang', 'Tanggal Operasional', 'Waktu', 'Shift', 'Kasir Shift', 'Jenis', 'Kategori', 'Nominal (Rp)', 'Catatan', 'Dicatat oleh'],
                'rows' => array_map(static fn (array $e): array => [
                    Outlet::name($e['outlet_id']), $e['business_date'], $e['at_local'], $e['shift_no'], $e['cashier_name'], ShiftService::ENTRY_LABELS[$e['entry_type']] ?? $e['entry_type'],
                    $e['category_name'] ?? '-', Decimal::trim((string) $e['amount']), $e['note'] ?? '', $e['created_by_name'],
                ], $rows),
                'numeric' => [7],
            ],
        ]);
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function cashFilter(string $from, string $to, ?string $type, ?int $categoryId): array
    {
        $where = 'e.business_date BETWEEN ? AND ? AND ' . Outlet::sql('e.outlet_id');
        $params = [$from, $to];
        if ($type !== null && isset(ShiftService::ENTRY_LABELS[$type])) {
            $where .= ' AND e.entry_type = ?';
            $params[] = $type;
        }
        if ($categoryId !== null) {
            $where .= ' AND e.category_id = ?';
            $params[] = $categoryId;
        }

        return [$where, $params];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function audit(?string $action, int $limit, int $offset): array
    {
        $this->actor->require('audit.view', 'Anda tidak memiliki izin melihat log audit.');
        $where = 'WHERE (outlet_id IS NULL OR ' . Outlet::sql() . ')' . ($action !== null ? ' AND action LIKE ?' : '');
        $params = $action !== null ? [addcslashes($action, '%_\\') . '%'] : [];
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM pos_audit_logs $where", $params);

        return ['total' => $total, 'items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'action' => $r['action'],
            'actor' => $r['actor_name'],
            'target' => $r['target_label'],
            'target_type' => $r['target_type'],
            'context' => $r['context'] !== null ? json_decode((string) $r['context'], true) : null,
            'ip' => $r['ip_address'],
            'at' => $r['created_at'],
        ], $this->db->all("SELECT * FROM pos_audit_logs $where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params))];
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
