<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Stock;

use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Decimal;
use VanDamik\StockInput\Core\Outlet;

/**
 * The single write path for stock in Van Damik OS (see docs/KONTRAK-STOK.md).
 *
 * Every outlet has its own stock: one balance row per outlet and raw material.
 *
 * Contract — identical in every app that writes stock (Inventory, POS, Stock Input):
 *  1. Run inside one database transaction together with the business document.
 *  2. lock() the balance rows first, always in ascending item_id order
 *     (SELECT ... FOR UPDATE), so concurrent writers never deadlock or race.
 *  3. post() one ledger row per item: signed qty_change in the item's base unit,
 *     the resulting balance_after, and a unique ref_key (double posting is
 *     rejected by the database itself).
 *  4. Update inventory_stock_balances in the same transaction. A balance may
 *     never go below zero (checked here and by a CHECK constraint).
 *  5. Never UPDATE or DELETE ledger rows; corrections are new reversing rows.
 */
final class StockLedger
{
    /** @var array<int, array{item_id: int, on_hand: string, name: string, unit_code: string, status: string}> */
    private array $locked = [];

    /** Stock of one outlet: the chosen one, or the outlet of the document that is being changed. */
    private readonly int $outletId;

    public function __construct(private readonly Db $db, ?int $outletId = null)
    {
        $this->outletId = $outletId ?? Outlet::id();
    }

    /**
     * Locks the balance rows of these items. Must be called inside a transaction.
     *
     * @param list<int> $itemIds
     * @return array<int, array{item_id: int, on_hand: string, name: string, unit_code: string, status: string}>
     */
    public function lock(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        sort($itemIds);
        if ($itemIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));

        // Exclusive row locks FIRST. (An INSERT IGNORE before this would take shared locks on the
        // existing rows; two transactions upgrading S→X on the same row deadlock each other.)
        $select = "SELECT b.item_id, b.on_hand, i.name, i.status, u.code AS unit_code
             FROM inventory_stock_balances b
             JOIN inventory_items i ON i.id = b.item_id
             JOIN inventory_units u ON u.id = i.base_unit_id
             WHERE b.outlet_id = {$this->outletId} AND b.item_id IN ($placeholders)
             ORDER BY b.item_id
             FOR UPDATE";
        $rows = $this->db->all($select, $itemIds);
        if (count($rows) < count($itemIds)) {
            // Defensive, rare: an item created by an older import lacks its balance row.
            $this->db->run("INSERT IGNORE INTO inventory_stock_balances (outlet_id, item_id, on_hand) SELECT {$this->outletId}, id, 0 FROM inventory_items WHERE id IN ($placeholders)", $itemIds);
            $rows = $this->db->all($select, $itemIds);
        }
        foreach ($rows as $row) {
            $this->locked[(int) $row['item_id']] = [
                'item_id' => (int) $row['item_id'],
                'on_hand' => Decimal::round((string) $row['on_hand'], 4),
                'name' => (string) $row['name'],
                'unit_code' => (string) $row['unit_code'],
                'status' => (string) $row['status'],
            ];
        }
        foreach ($itemIds as $id) {
            if (!isset($this->locked[$id])) {
                throw ApiException::notFound('Bahan baku #' . $id . ' tidak ditemukan.', 'item_not_found');
            }
        }

        return array_intersect_key($this->locked, array_flip($itemIds));
    }

    public function onHand(int $itemId): string
    {
        return $this->requireLocked($itemId)['on_hand'];
    }

    /**
     * Writes one ledger row and updates the balance. Returns the movement id.
     *
     * @param array{
     *   item_id: int, type: string, qty_change: string, source_type: string, source_id?: int|null,
     *   source_ref?: string|null, ref_key: string, unit_cost?: string|null, reverses?: int|null,
     *   reason?: string|null, user_id?: int|null, user_name?: string|null
     * } $m
     */
    public function post(array $m): int
    {
        $item = $this->requireLocked($m['item_id']);
        $change = Decimal::round($m['qty_change'], 4);
        if (Decimal::isZero($change)) {
            throw new \LogicException('Stock movement with zero quantity.');
        }
        $after = Decimal::add($item['on_hand'], $change, 4);
        if (Decimal::isNegative($after)) {
            throw new ApiException(409, 'insufficient_stock', sprintf(
                'Stok %s tidak mencukupi. Tersedia %s %s, dibutuhkan %s %s.',
                $item['name'],
                Decimal::trim($item['on_hand']),
                $item['unit_code'],
                Decimal::trim(Decimal::negate($change)),
                $item['unit_code']
            ), ['shortages' => [[
                'item_id' => $item['item_id'],
                'name' => $item['name'],
                'unit' => $item['unit_code'],
                'available' => Decimal::trim($item['on_hand']),
                'required' => Decimal::trim(Decimal::negate($change)),
            ]]]);
        }

        try {
            $id = $this->db->insert(
                'INSERT INTO inventory_stock_movements
                   (outlet_id, item_id, movement_type, qty_change, balance_after, unit_cost, source_module, source_type, source_id,
                    source_ref, ref_key, reverses_movement_id, reason, item_name, unit_code, created_by, created_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, \'inventory\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->outletId, $item['item_id'], $m['type'], $change, $after, $m['unit_cost'] ?? null, $m['source_type'],
                    $m['source_id'] ?? null, $m['source_ref'] ?? null, $m['ref_key'], $m['reverses'] ?? null,
                    isset($m['reason']) ? mb_substr((string) $m['reason'], 0, 255) : null,
                    $item['name'], $item['unit_code'], $m['user_id'] ?? null, $m['user_name'] ?? null,
                ]
            );
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                throw ApiException::conflict('Dokumen ini sudah pernah diposting ke stok.', 'already_posted');
            }
            throw $e;
        }

        $this->db->run(
            'UPDATE inventory_stock_balances SET on_hand = ?, last_movement_id = ?, updated_at = UTC_TIMESTAMP() WHERE outlet_id = ? AND item_id = ?',
            [$after, $id, $this->outletId, $item['item_id']]
        );
        $this->locked[$item['item_id']]['on_hand'] = $after;

        return $id;
    }

    /** @return array{item_id: int, on_hand: string, name: string, unit_code: string, status: string} */
    private function requireLocked(int $itemId): array
    {
        if (!isset($this->locked[$itemId])) {
            throw new \LogicException('Balance row not locked: ' . $itemId);
        }

        return $this->locked[$itemId];
    }
}
