<?php

declare(strict_types=1);

namespace VanDamik\Pos\Stock;

use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Outlet;

/**
 * POS side of the Van Damik OS stock contract (authoritative description:
 * Inventory-Purchase/docs/KONTRAK-STOK.md). POS writes ONLY to the shared
 * tables owned by Inventory & Purchase:
 *
 *   inventory_stock_balances   one balance per raw material PER OUTLET
 *   inventory_stock_movements  the ledger (sale_out, sale_reversal)
 *
 * Rules (same as Inventory): one DB transaction per document, lock balance
 * rows in ascending item_id order with SELECT ... FOR UPDATE, write one ledger
 * row per item with a unique ref_key, update the balance in the same
 * transaction, never go below zero, never update/delete ledger rows.
 *
 * POS addition: QRIS orders waiting for payment hold stock in
 * pos_stock_reservations (with an expiry). "Available" = on hand − active,
 * unexpired reservations of OTHER transactions. Reservations are written only
 * while holding the balance lock, so availability is always computed consistently.
 */
final class StockLedger
{
    /** @var array<int, array{item_id: int, on_hand: string, reserved: string, name: string, unit_code: string, status: string}> */
    private array $locked = [];

    /** Stock of one outlet: the chosen one, or the outlet of the document that is being changed. */
    private readonly int $outletId;

    public function __construct(private readonly Db $db, ?int $outletId = null)
    {
        $this->outletId = $outletId ?? Outlet::id();
    }

    /**
     * @param list<int> $itemIds
     * @return array<int, array{item_id: int, on_hand: string, reserved: string, name: string, unit_code: string, status: string}>
     */
    public function lock(array $itemIds, ?int $excludeTransactionId = null): array
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        sort($itemIds);
        if ($itemIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($itemIds), '?'));

        // Exclusive row locks FIRST (an INSERT IGNORE first would take shared locks → S→X deadlocks).
        $select = "SELECT b.item_id, b.on_hand, i.name, i.status, u.code AS unit_code
             FROM inventory_stock_balances b
             JOIN inventory_items i ON i.id = b.item_id
             JOIN inventory_units u ON u.id = i.base_unit_id
             WHERE b.outlet_id = {$this->outletId} AND b.item_id IN ($in)
             ORDER BY b.item_id
             FOR UPDATE";
        $rows = $this->db->all($select, $itemIds);
        if (count($rows) < count($itemIds)) {
            $this->db->run("INSERT IGNORE INTO inventory_stock_balances (outlet_id, item_id, on_hand) SELECT {$this->outletId}, id, 0 FROM inventory_items WHERE id IN ($in)", $itemIds);
            $rows = $this->db->all($select, $itemIds);
        }
        $reserved = [];
        foreach ($this->db->all(
            "SELECT inventory_item_id, SUM(qty) AS qty FROM pos_stock_reservations
             WHERE outlet_id = {$this->outletId} AND status = 'active' AND expires_at > UTC_TIMESTAMP() AND inventory_item_id IN ($in)"
            . ($excludeTransactionId !== null ? ' AND transaction_id <> ?' : '')
            . ' GROUP BY inventory_item_id',
            $excludeTransactionId !== null ? [...$itemIds, $excludeTransactionId] : $itemIds
        ) as $r) {
            $reserved[(int) $r['inventory_item_id']] = Decimal::round((string) $r['qty'], 4);
        }
        foreach ($rows as $row) {
            $id = (int) $row['item_id'];
            $this->locked[$id] = [
                'item_id' => $id,
                'on_hand' => Decimal::round((string) $row['on_hand'], 4),
                'reserved' => $reserved[$id] ?? '0.0000',
                'name' => (string) $row['name'],
                'unit_code' => (string) $row['unit_code'],
                'status' => (string) $row['status'],
            ];
        }
        foreach ($itemIds as $id) {
            if (!isset($this->locked[$id])) {
                throw ApiException::conflict('Bahan baku #' . $id . ' pada resep tidak ditemukan di Inventory. Periksa BOM produk.', 'recipe_item_missing');
            }
        }

        return array_intersect_key($this->locked, array_flip($itemIds));
    }

    public function available(int $itemId): string
    {
        $row = $this->row($itemId);

        return Decimal::sub($row['on_hand'], $row['reserved'], 4);
    }

    /**
     * Throws 409 insufficient_stock listing EVERY short item (the cart stays as it is).
     *
     * @param array<int, string> $required item_id => qty in base unit
     */
    public function assertAvailable(array $required): void
    {
        $short = [];
        foreach ($required as $itemId => $qty) {
            $row = $this->row($itemId);
            $available = Decimal::max($this->available($itemId), '0');
            if (Decimal::cmp($available, $qty) < 0) {
                $short[] = [
                    'item_id' => $itemId,
                    'name' => $row['name'],
                    'unit' => $row['unit_code'],
                    'available' => Decimal::trim($available),
                    'required' => Decimal::trim($qty),
                    'reserved' => Decimal::trim($row['reserved']),
                ];
            }
        }
        if ($short === []) {
            return;
        }
        // Every short ingredient, not only the first: "Milo: stok tersedia 0 sachet, kebutuhan 2 sachet."
        $messages = array_map(static fn (array $s): string => sprintf(
            '%s: stok tersedia %s %s, kebutuhan %s %s%s.',
            $s['name'],
            self::fmt($s['available']),
            $s['unit'],
            self::fmt($s['required']),
            $s['unit'],
            Decimal::isPositive($s['reserved']) ? ' (' . self::fmt($s['reserved']) . ' ' . $s['unit'] . ' sedang ditahan tagihan QRIS)' : ''
        ), $short);

        throw new ApiException(409, 'insufficient_stock', 'Stok bahan tidak mencukupi. ' . implode(' ', $messages), ['shortages' => $short]);
    }

    /** @param array{item_id: int, type: string, qty_change: string, source_type: string, source_id?: int|null, source_ref?: string|null, ref_key: string, reverses?: int|null, reason?: string|null, user_id?: int|null, user_name?: string|null} $m */
    public function post(array $m): int
    {
        $row = $this->row($m['item_id']);
        $change = Decimal::round($m['qty_change'], 4);
        if (Decimal::isZero($change)) {
            throw new \LogicException('Stock movement with zero quantity.');
        }
        $after = Decimal::add($row['on_hand'], $change, 4);
        if (Decimal::isNegative($after)) {
            $this->assertAvailable([$row['item_id'] => Decimal::negate($change)]);
            throw new \LogicException('Negative stock');
        }

        try {
            $id = $this->db->insert(
                'INSERT INTO inventory_stock_movements
                   (outlet_id, item_id, movement_type, qty_change, balance_after, source_module, source_type, source_id, source_ref,
                    ref_key, reverses_movement_id, reason, item_name, unit_code, created_by, created_by_name)
                 VALUES (?, ?, ?, ?, ?, \'pos\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->outletId, $row['item_id'], $m['type'], $change, $after, $m['source_type'], $m['source_id'] ?? null, $m['source_ref'] ?? null,
                    $m['ref_key'], $m['reverses'] ?? null, isset($m['reason']) ? mb_substr((string) $m['reason'], 0, 255) : null,
                    $row['name'], $row['unit_code'], $m['user_id'] ?? null, $m['user_name'] ?? null,
                ]
            );
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                throw ApiException::conflict('Stok untuk transaksi ini sudah pernah diproses.', 'already_posted');
            }
            throw $e;
        }
        $this->db->run(
            'UPDATE inventory_stock_balances SET on_hand = ?, last_movement_id = ?, updated_at = UTC_TIMESTAMP() WHERE outlet_id = ? AND item_id = ?',
            [$after, $id, $this->outletId, $row['item_id']]
        );
        $this->locked[$row['item_id']]['on_hand'] = $after;

        return $id;
    }

    /** @return array{item_id: int, on_hand: string, reserved: string, name: string, unit_code: string, status: string} */
    public function row(int $itemId): array
    {
        return $this->locked[$itemId] ?? throw new \LogicException('Balance row not locked: ' . $itemId);
    }

    private static function fmt(string $value): string
    {
        return str_replace('.', ',', Decimal::trim($value));
    }
}
