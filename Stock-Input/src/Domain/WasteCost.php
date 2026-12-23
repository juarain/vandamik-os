<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Decimal;

/**
 * What damaged goods cost, per unit of the master data (g, ml, pcs …). Read from Inventory & Purchase:
 *   1. the last purchase price that was really received (this outlet first, then any outlet)
 *   2. the standard price of a supplier
 * Nothing found = null. A value is never made up; an Admin fills it in.
 */
final class WasteCost
{
    public const SOURCES = ['purchase' => 'Harga pembelian terakhir', 'supplier' => 'Harga standar supplier', 'admin' => 'Diisi Admin'];

    /** @return array{unit_cost: string, source: string}|null */
    public static function forItem(Db $db, int $itemId, int $outletId): ?array
    {
        $cost = $db->scalar(
            "SELECT unit_cost FROM inventory_stock_movements m WHERE item_id = ? AND movement_type = 'purchase_in' AND unit_cost > 0
               AND NOT EXISTS (SELECT 1 FROM inventory_stock_movements r WHERE r.reverses_movement_id = m.id)
             ORDER BY outlet_id = ? DESC, id DESC LIMIT 1",
            [$itemId, $outletId]
        );
        if ($cost !== null && $cost !== false) {
            return ['unit_cost' => Decimal::round((string) $cost, 6), 'source' => 'purchase'];
        }
        $price = $db->one('SELECT price, unit_factor FROM inventory_supplier_items WHERE item_id = ? AND price > 0 ORDER BY updated_at DESC, supplier_id LIMIT 1', [$itemId]);

        return $price === null ? null : ['unit_cost' => Decimal::div((string) $price['price'], (string) $price['unit_factor'], 6), 'source' => 'supplier'];
    }

    /** Whole rupiah; goods with a known cost are worth at least Rp1. */
    public static function value(string $qty, string $unitCost): int
    {
        return max(1, (int) Decimal::round(Decimal::mul($qty, $unitCost, 4), 0));
    }

    /**
     * Units in which an Admin may type the price: the unit of the report and others of the same kind (g → kg).
     *
     * @return list<array{code: string, factor: string}> factor = how many report units are in one of these
     */
    public static function units(Db $db, ?string $code): array
    {
        static $all = null;
        $all ??= $db->all("SELECT code, dimension, factor, status FROM inventory_units ORDER BY factor DESC");
        $own = null;
        foreach ($all as $u) {
            $own = $u['code'] === $code ? $u : $own;
        }
        if ($own === null) {
            return $code === null ? [] : [['code' => $code, 'factor' => '1']];
        }
        $out = [];
        foreach ($all as $u) {
            if ($u['dimension'] === $own['dimension'] && ($u['status'] === 'active' || $u === $own)) {
                $out[] = ['code' => (string) $u['code'], 'factor' => Decimal::trim(Decimal::div((string) $u['factor'], (string) $own['factor'], 6))];
            }
        }

        return $out;
    }
}
