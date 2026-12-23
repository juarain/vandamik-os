<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Input;
use VanDamik\Inventory\Core\Outlet;
use VanDamik\Inventory\Core\Support;
use VanDamik\Inventory\Stock\StockLedger;

/** Stock list/detail (read-only for staff), movement history, adjustments, dashboard summary. */
final class StockService
{
    public const ADJUST_REASONS = [
        'count' => 'Stok opname (hitung fisik)',
        'damaged' => 'Rusak',
        'expired' => 'Kedaluwarsa',
        'lost' => 'Hilang',
        'correction' => 'Koreksi salah input',
        'opening' => 'Stok awal',
        'reset' => 'Reset stok',
        'other' => 'Lainnya',
    ];

    /** Word the user types to confirm a stock reset. */
    public const RESET_CONFIRM = 'RESET';

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    public static function status(string $onHand, string $min): string
    {
        if (!Decimal::isPositive($onHand)) {
            return 'out';
        }

        return Decimal::isPositive($min) && Decimal::cmp($onHand, $min) <= 0 ? 'low' : 'safe';
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $search, ?int $categoryId, ?string $status, string $sort): array
    {
        $this->actor->require('stock.view');
        $where = ["i.status = 'active'"];
        $params = [];
        if ($search !== null) {
            $where[] = '(i.name LIKE ? OR i.sku LIKE ?)';
            $params[] = Support::like($search);
            $params[] = Support::like($search);
        }
        if ($categoryId !== null) {
            $where[] = 'i.category_id = ?';
            $params[] = $categoryId;
        }
        $rows = $this->db->all(
            'SELECT i.id, i.name, i.sku, i.min_stock, i.category_id, c.name AS category_name, u.code AS unit_code,
                    COALESCE(b.on_hand, 0) AS on_hand, b.updated_at
             FROM inventory_items i
             JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id
             LEFT JOIN ' . Outlet::stock() . ' b ON b.item_id = i.id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY i.name',
            $params
        );

        $out = [];
        foreach ($rows as $r) {
            $st = self::status((string) $r['on_hand'], (string) $r['min_stock']);
            if ($status !== null && $st !== $status) {
                continue;
            }
            $out[] = [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                'sku' => $r['sku'],
                'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
                'category_name' => $r['category_name'],
                'unit' => $r['unit_code'],
                'on_hand' => Decimal::trim((string) $r['on_hand']),
                'min_stock' => Decimal::trim((string) $r['min_stock']),
                'status' => $st,
                'updated_at' => $r['updated_at'],
            ];
        }
        if ($sort === 'lowest') {
            // Most urgent first: out → low → safe, then by how close to the minimum.
            $rank = ['out' => 0, 'low' => 1, 'safe' => 2];
            usort($out, static function (array $a, array $b) use ($rank): int {
                $byStatus = $rank[$a['status']] <=> $rank[$b['status']];
                if ($byStatus !== 0) {
                    return $byStatus;
                }

                return Decimal::cmp(self::ratio($a), self::ratio($b)) ?: strcmp($a['name'], $b['name']);
            });
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function ratio(array $row): string
    {
        $min = (string) $row['min_stock'];

        return Decimal::isPositive($min) ? Decimal::div((string) $row['on_hand'], $min, 4) : '999999';
    }

    /** @return array<string, mixed> */
    public function detail(int $id): array
    {
        $this->actor->require('stock.view');
        $r = $this->db->one(
            'SELECT i.*, c.name AS category_name, u.code AS unit_code, u.name AS unit_name, u.dimension,
                    COALESCE(b.on_hand, 0) AS on_hand, b.updated_at AS balance_updated_at
             FROM inventory_items i
             JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id
             LEFT JOIN ' . Outlet::stock() . ' b ON b.item_id = i.id
             WHERE i.id = ?',
            [$id]
        );
        if ($r === null || ($r['status'] !== 'active' && !$this->actor->can('master.manage'))) {
            throw ApiException::notFound('Bahan baku tidak ditemukan.');
        }

        $data = [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'sku' => $r['sku'],
            'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
            'category_name' => $r['category_name'],
            'base_unit_id' => (int) $r['base_unit_id'],
            'unit' => $r['unit_code'],
            'unit_name' => $r['unit_name'],
            'dimension' => $r['dimension'],
            'on_hand' => Decimal::trim((string) $r['on_hand']),
            'min_stock' => Decimal::trim((string) $r['min_stock']),
            'status' => self::status((string) $r['on_hand'], (string) $r['min_stock']),
            'item_status' => $r['status'],
            'notes' => $r['notes'],
            'updated_at' => $r['balance_updated_at'],
            'purchase_units' => (new Units($this->db))->optionsFor([$id])[$id] ?? [],
            'movements' => null,
            'last_purchase' => null,
            'can' => [
                'history' => $this->actor->can('stock.history'),
                'adjust' => $this->actor->can('stock.adjust'),
                'manage' => $this->actor->can('master.manage'),
            ],
        ];
        if ($this->actor->can('stock.history')) {
            $data['movements'] = $this->movements($id, 15, 0)['items'];
        }
        if ($this->actor->can('purchase.view_all')) {
            $last = $this->db->one(
                "SELECT p.purchase_no, p.purchase_date, p.supplier_name, p.store_name, pi.unit_label, pi.unit_price, pi.unit_factor
                 FROM inventory_purchase_items pi JOIN inventory_purchases p ON p.id = pi.purchase_id
                 WHERE pi.item_id = ? AND " . Outlet::sql('p.outlet_id') . " AND p.status IN ('approved','partially_received','received')
                 ORDER BY p.purchase_date DESC, p.id DESC LIMIT 1",
                [$id]
            );
            if ($last !== null) {
                $data['last_purchase'] = [
                    'purchase_no' => $last['purchase_no'],
                    'date' => $last['purchase_date'],
                    'supplier' => $last['supplier_name'] ?? $last['store_name'],
                    'unit_label' => $last['unit_label'],
                    'unit_price' => Decimal::trim((string) $last['unit_price']),
                    'price_per_base' => Decimal::trim(Decimal::div((string) $last['unit_price'], (string) $last['unit_factor'], 2)),
                ];
            }
        }

        return $data;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function movements(int $itemId, int $limit, int $offset, ?string $type = null): array
    {
        $this->actor->require('stock.history', 'Anda tidak memiliki izin melihat riwayat stok.');
        $where = Outlet::sql('m.outlet_id') . ' AND m.item_id = ?';
        $params = [$itemId];
        if ($type !== null) {
            $where .= ' AND m.movement_type = ?';
            $params[] = $type;
        }
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_stock_movements m WHERE $where", $params);
        $rows = $this->db->all(
            "SELECT m.* FROM inventory_stock_movements m WHERE $where ORDER BY m.id DESC LIMIT $limit OFFSET $offset",
            $params
        );
        $showCost = $this->actor->can('purchase.view_all');

        return ['total' => $total, 'items' => array_map(static fn (array $m): array => [
            'id' => (int) $m['id'],
            'type' => $m['movement_type'],
            'outlet_name' => Outlet::isAll() ? Outlet::name($m['outlet_id']) : null,
            'qty_change' => Decimal::trim((string) $m['qty_change']),
            'balance_after' => Decimal::trim((string) $m['balance_after']),
            'balance_before' => Decimal::trim(Decimal::sub((string) $m['balance_after'], (string) $m['qty_change'], 4)),
            'unit' => $m['unit_code'],
            'unit_cost' => $showCost && $m['unit_cost'] !== null ? Decimal::trim((string) $m['unit_cost']) : null,
            'source_module' => $m['source_module'],
            'source_type' => $m['source_type'],
            'source_id' => $m['source_id'] === null ? null : (int) $m['source_id'],
            'source_ref' => $m['source_ref'],
            'reason' => $m['reason'],
            'reverses' => $m['reverses_movement_id'] === null ? null : (int) $m['reverses_movement_id'],
            'by' => $m['created_by_name'],
            'at' => $m['created_at'],
        ], $rows)];
    }

    // ================================================================ adjustments

    /** @return array<string, mixed> */
    /**
     * One adjustment. The normal way (the only one in the app) is a physical count: send the
     * ACTUAL stock as qty (mode "count", the default) and the difference is posted.
     * "in"/"out" remain for API compatibility. The note is optional.
     *
     * @return array<string, mixed>
     */
    public function adjust(array $data): array
    {
        $this->actor->require('stock.adjust', 'Anda tidak memiliki izin melakukan penyesuaian stok.');
        $in = new Input($data);
        $itemId = $in->int('item_id', true, 1, PHP_INT_MAX, 'Bahan baku');
        $mode = $in->enum('mode', ['in', 'out', 'count'], 'count', 'Jenis penyesuaian');
        $qty = $in->dec('qty', 4, true, '0', $mode !== 'count', '99999999999999', $mode === 'count' ? 'Stok aktual' : 'Jumlah');
        $reasonCode = $in->enum('reason_code', array_keys(self::ADJUST_REASONS), $mode === 'count' ? 'count' : 'correction', 'Alasan');
        $reason = $in->str('reason', 255, false, 'Catatan') ?? self::ADJUST_REASONS[$reasonCode ?? 'count'];
        $key = $in->str('idempotency_key', 64, true);
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci permintaan tidak valid.');
        }
        $in->done();

        $existing = $this->db->one('SELECT id FROM inventory_adjustments WHERE idempotency_key = ?', [$key]);
        if ($existing !== null) {
            return $this->adjustmentRow((int) $existing['id']);
        }
        Outlet::id(); // one outlet must be chosen

        try {
            $id = $this->db->transaction(function () use ($itemId, $mode, $qty, $reasonCode, $reason, $key): int {
                $ledger = new StockLedger($this->db);
                $ledger->lock([$itemId]);
                $before = $ledger->onHand($itemId);
                $change = match ($mode) {
                    'in' => $qty,
                    'out' => Decimal::negate($qty),
                    default => Decimal::sub($qty, $before, 4),
                };
                if (Decimal::isZero($change)) {
                    throw ApiException::validation(['qty' => 'Stok aktual sama dengan stok sekarang — tidak ada yang perlu disesuaikan.']);
                }

                return $this->postAdjustment($itemId, $change, $reasonCode, $reason, $key, $ledger);
            });
        } catch (\PDOException $e) {
            // Same request sent twice at the same moment: the first one won; return its result.
            $existing = Db::isDuplicateKey($e) ? $this->db->one('SELECT id FROM inventory_adjustments WHERE idempotency_key = ?', [$key]) : null;
            if ($existing === null) {
                throw $e;
            }
            $id = (int) $existing['id'];
        }

        return $this->adjustmentRow($id);
    }

    /**
     * Stock opname for many items at once: lines = [{item_id, actual}]. Lines whose actual equals
     * the current stock are skipped. All rows are posted in ONE transaction (all or nothing);
     * sending the same request twice posts nothing new.
     *
     * mode "reset" (Reset Stok): the same, but the user picked the items to set back to their real
     * physical stock (blank = 0) and confirmed by typing RESET. It is recorded as "Reset stok"
     * (stock before, after, time, user) — a NEW ledger row per item; no history is ever deleted.
     *
     * @return array{items: list<array<string, mixed>>, changed: int, unchanged: int}
     */
    public function adjustBatch(array $data): array
    {
        $this->actor->require('stock.adjust', 'Anda tidak memiliki izin melakukan penyesuaian stok.');
        $in = new Input($data);
        $key = $in->str('idempotency_key', 40, true);
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci permintaan tidak valid.');
        }
        $mode = $in->enum('mode', ['count', 'reset'], 'count', 'Jenis');
        if ($mode === 'reset' && strtoupper(trim((string) $in->raw('confirm'))) !== self::RESET_CONFIRM) {
            $in->error('confirm', 'Ketik ' . self::RESET_CONFIRM . ' untuk mengonfirmasi reset stok.');
        }
        $note = $in->str('note', 255, false, 'Catatan');
        $raw = $in->list('lines', true, 500, 'Daftar bahan');
        $lines = [];
        foreach ($raw as $i => $r) {
            $line = new Input(is_array($r) ? $r : []);
            $itemId = $line->int('item_id', true, 1, PHP_INT_MAX, 'Bahan');
            $actual = $line->dec('actual', 4, true, '0', false, '99999999999999', 'Stok aktual');
            if (!$line->ok() || $itemId === null || $actual === null) {
                $in->error('lines.' . $i . '.actual', 'Isi stok aktual dengan angka 0 atau lebih.');
                continue;
            }
            if (isset($lines[$itemId])) {
                $in->error('lines.' . $i . '.actual', 'Bahan yang sama dikirim dua kali.');
                continue;
            }
            $lines[$itemId] = $actual;
        }
        $in->done();
        $reasonCode = $mode === 'reset' ? 'reset' : 'count';
        $reason = $note ?? self::ADJUST_REASONS[$reasonCode];
        $keyFor = static fn (int $itemId): string => $key . '-' . $itemId;

        $existing = $this->db->all('SELECT id FROM inventory_adjustments WHERE idempotency_key LIKE ?', [addcslashes((string) $key, '%_\\') . '-%']);
        if ($existing !== []) {
            return ['items' => array_map(fn (array $r): array => $this->adjustmentRow((int) $r['id']), $existing), 'changed' => count($existing), 'unchanged' => count($lines) - count($existing)];
        }

        try {
            $ids = $this->db->transaction(function () use ($lines, $reason, $reasonCode, $keyFor): array {
                $ledger = new StockLedger($this->db);
                $locked = $ledger->lock(array_keys($lines));
                $ids = [];
                $summary = [];
                foreach ($lines as $itemId => $actual) {
                    if ($locked[$itemId]['status'] !== 'active') {
                        throw ApiException::validation(['lines' => $locked[$itemId]['name'] . ' sudah nonaktif.']);
                    }
                    $before = $ledger->onHand($itemId);
                    $change = Decimal::sub($actual, $before, 4);
                    $summary[] = ['item' => $locked[$itemId]['name'], 'before' => Decimal::trim($before), 'after' => Decimal::trim($actual), 'unit' => $locked[$itemId]['unit_code']];
                    if (!Decimal::isZero($change)) {
                        $ids[] = $this->postAdjustment($itemId, $change, $reasonCode, $reason, $keyFor($itemId), $ledger, $reasonCode === 'reset' ? 'stock_reset' : 'adjustment');
                    }
                }
                if ($reasonCode === 'reset') {
                    // One entry for the whole reset, with every chosen item (also the unchanged ones).
                    $this->audit->record('stock.reset', 'stock', null, 'Reset stok ' . count($lines) . ' bahan', ['reason' => $reason, 'items' => $summary, 'changed' => count($ids)]);
                }

                return $ids;
            });
        } catch (\PDOException $e) {
            if (!Db::isDuplicateKey($e)) {
                throw $e;
            }
            $ids = array_column($this->db->all('SELECT id FROM inventory_adjustments WHERE idempotency_key LIKE ?', [addcslashes((string) $key, '%_\\') . '-%']), 'id');
        }

        return ['items' => array_map(fn ($id): array => $this->adjustmentRow((int) $id), $ids), 'changed' => count($ids), 'unchanged' => count($lines) - count($ids)];
    }

    /**
     * Posts an adjustment document + its ledger row. Caller must hold a transaction
     * (MasterService uses this for the opening stock of a new item).
     */
    public function postAdjustment(int $itemId, string $change, string $reasonCode, string $reason, string $key, ?StockLedger $ledger = null, string $sourceType = 'adjustment'): int
    {
        return $this->db->transaction(function () use ($itemId, $change, $reasonCode, $reason, $key, $ledger, $sourceType): int {
            if ($ledger === null) {
                $ledger = new StockLedger($this->db);
                $ledger->lock([$itemId]);
            }
            $before = $ledger->onHand($itemId);
            $after = Decimal::add($before, $change, 4);
            $number = Support::nextNumber($this->db, 'inventory_sequences', 'ADJ', 'PS');
            $type = $reasonCode === 'opening' ? 'opening' : (Decimal::isPositive($change) ? 'adjustment_in' : 'adjustment_out');
            // Document first (its unique idempotency_key stops a double submit), then the ledger row.
            $id = $this->db->insert(
                'INSERT INTO inventory_adjustments (outlet_id, adjustment_no, item_id, reason_code, reason, qty_before, qty_change, qty_after, idempotency_key, created_by, created_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [Outlet::id(), $number, $itemId, $reasonCode, $reason, $before, $change, Decimal::max($after, '0'), $key, $this->actor->userId, $this->actor->name]
            );
            $movementId = $ledger->post([
                'item_id' => $itemId,
                'type' => $type,
                'qty_change' => $change,
                'source_type' => $sourceType,
                'source_id' => $id,
                'source_ref' => $number,
                'ref_key' => 'adjustment:' . $key,
                'reason' => $reason === self::ADJUST_REASONS[$reasonCode] ? $reason : self::ADJUST_REASONS[$reasonCode] . ' — ' . $reason,
                'user_id' => $this->actor->userId,
                'user_name' => $this->actor->name,
            ]);
            $this->db->run('UPDATE inventory_adjustments SET movement_id = ? WHERE id = ?', [$movementId, $id]);
            $this->audit->record('stock.adjusted', 'item', $itemId, $number, [
                'reason_code' => $reasonCode, 'reason' => $reason, 'before' => $before, 'change' => $change, 'after' => $after,
            ]);

            return $id;
        });
    }

    /** @return array<string, mixed> */
    private function adjustmentRow(int $id): array
    {
        $r = $this->db->one(
            'SELECT a.*, i.name AS item_name, u.code AS unit FROM inventory_adjustments a
             JOIN inventory_items i ON i.id = a.item_id JOIN inventory_units u ON u.id = i.base_unit_id WHERE a.id = ?',
            [$id]
        );

        return [
            'id' => (int) $r['id'],
            'number' => $r['adjustment_no'],
            'item_id' => (int) $r['item_id'],
            'item_name' => $r['item_name'],
            'unit' => $r['unit'],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'reason_code' => $r['reason_code'],
            'reason_label' => self::ADJUST_REASONS[$r['reason_code']] ?? $r['reason_code'],
            'reason' => $r['reason'],
            'qty_before' => Decimal::trim((string) $r['qty_before']),
            'qty_change' => Decimal::trim((string) $r['qty_change']),
            'qty_after' => Decimal::trim((string) $r['qty_after']),
            'by' => $r['created_by_name'],
            'at' => $r['created_at'],
        ];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function adjustments(?int $itemId, int $limit, int $offset): array
    {
        $this->actor->require('stock.adjust');
        $where = 'WHERE ' . Outlet::sql('a.outlet_id') . ($itemId !== null ? ' AND a.item_id = ?' : '');
        $params = $itemId !== null ? [$itemId] : [];
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_adjustments a $where", $params);
        $ids = $this->db->all("SELECT a.id FROM inventory_adjustments a $where ORDER BY a.id DESC LIMIT $limit OFFSET $offset", $params);

        return ['total' => $total, 'items' => array_map(fn (array $r): array => $this->adjustmentRow((int) $r['id']), $ids)];
    }

    // ================================================================ summary & lookups

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $this->actor->require('stock.view');
        $counts = ['total' => 0, 'safe' => 0, 'low' => 0, 'out' => 0];
        $urgent = [];
        foreach ($this->list(null, null, null, 'lowest') as $row) {
            $counts['total']++;
            $counts[$row['status']]++;
            if ($row['status'] !== 'safe' && count($urgent) < 8) {
                $urgent[] = $row;
            }
        }

        $mine = [];
        foreach ($this->db->all(
            "SELECT status, COUNT(*) AS n FROM inventory_purchases WHERE " . Outlet::sql() . " AND created_by = ? AND status IN ('draft','submitted','returned','approved','partially_received') GROUP BY status",
            [$this->actor->userId]
        ) as $row) {
            $mine[$row['status']] = (int) $row['n'];
        }

        $queue = null;
        if ($this->actor->can('purchase.review') || $this->actor->can('purchase.receive')) {
            $queue = ['submitted' => 0, 'approved' => 0, 'partially_received' => 0];
            foreach ($this->db->all(
                "SELECT status, COUNT(*) AS n FROM inventory_purchases WHERE " . Outlet::sql() . " AND status IN ('submitted','approved','partially_received') GROUP BY status"
            ) as $row) {
                $queue[$row['status']] = (int) $row['n'];
            }
        }

        $recent = null;
        if ($this->actor->can('stock.history')) {
            $recent = array_map(static fn (array $m): array => [
                'item_id' => (int) $m['item_id'],
                'item_name' => $m['item_name'],
                'type' => $m['movement_type'],
                'qty_change' => Decimal::trim((string) $m['qty_change']),
                'balance_after' => Decimal::trim((string) $m['balance_after']),
                'unit' => $m['unit_code'],
                'source_module' => $m['source_module'],
                'source_type' => $m['source_type'],
                'source_ref' => $m['source_ref'],
                'by' => $m['created_by_name'],
                'at' => $m['created_at'],
            ], $this->db->all('SELECT * FROM inventory_stock_movements WHERE ' . Outlet::sql() . ' ORDER BY id DESC LIMIT 8'));
        }

        return ['stock' => $counts, 'urgent' => $urgent, 'my_purchases' => $mine, 'queue' => $queue, 'recent_movements' => $recent];
    }

    /** Everything the purchase form needs in one call. @return array<string, mixed> */
    public function lookups(): array
    {
        $this->actor->require('purchase.create');
        $items = $this->db->all(
            "SELECT i.id, i.name, i.sku, i.category_id, u.code AS unit_code FROM inventory_items i
             JOIN inventory_units u ON u.id = i.base_unit_id WHERE i.status = 'active' ORDER BY i.name"
        );
        $units = (new Units($this->db))->optionsFor(array_map(static fn (array $r): int => (int) $r['id'], $items));

        $suppliers = $this->db->all("SELECT id, name FROM inventory_suppliers WHERE status = 'active' ORDER BY name");
        $links = (new SupplierItems($this->db, $this->actor))->maps(array_map(static fn (array $r): int => (int) $r['id'], $suppliers));

        return [
            'items' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                'sku' => $r['sku'],
                'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
                'unit' => $r['unit_code'],
                'units' => $units[(int) $r['id']] ?? [],
            ], $items),
            'suppliers' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                // What this supplier sells, with the standard price: the Request Order form shows only these.
                'items' => array_map(
                    static fn (array $l): array => ['item_id' => $l['item_id'], 'unit_ref' => $l['unit_ref'], 'unit_label' => $l['unit_label'], 'unit_factor' => $l['unit_factor'], 'price' => $l['price']],
                    array_values($links[(int) $r['id']] ?? [])
                ),
            ], $suppliers),
            'can_price' => $this->actor->can('purchase.review'),
            'categories' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name']],
                $this->db->all("SELECT id, name FROM inventory_categories WHERE status = 'active' ORDER BY sort_order, name")),
            'allow_unregistered_store' => (bool) (Settings::all($this->db)['allow_unregistered_store'] ?? true),
        ];
    }

    /**
     * Ledger consistency: every balance must equal the sum of its ledger rows.
     *
     * @return array{checked: int, mismatches: list<array<string, mixed>>}
     */
    public function consistency(): array
    {
        $this->actor->require('reports.view');
        $rows = $this->db->all(
            'SELECT b.outlet_id, i.id, i.name, b.on_hand,
                    (SELECT COALESCE(SUM(m.qty_change), 0) FROM inventory_stock_movements m WHERE m.outlet_id = b.outlet_id AND m.item_id = b.item_id) AS ledger_sum,
                    (SELECT m2.balance_after FROM inventory_stock_movements m2 WHERE m2.outlet_id = b.outlet_id AND m2.item_id = b.item_id ORDER BY m2.id DESC LIMIT 1) AS last_after
             FROM inventory_stock_balances b JOIN inventory_items i ON i.id = b.item_id
             WHERE ' . Outlet::sql('b.outlet_id')
        );
        $mismatches = [];
        foreach ($rows as $r) {
            $onHand = (string) $r['on_hand'];
            $sum = (string) $r['ledger_sum'];
            $last = $r['last_after'] === null ? '0' : (string) $r['last_after'];
            if (Decimal::cmp($onHand, $sum) !== 0 || Decimal::cmp($onHand, $last) !== 0) {
                $mismatches[] = ['id' => (int) $r['id'], 'name' => $r['name'], 'on_hand' => Decimal::trim($onHand), 'ledger_sum' => Decimal::trim($sum), 'last_balance_after' => Decimal::trim($last)];
            }
        }

        return ['checked' => count($rows), 'mismatches' => $mismatches];
    }
}
