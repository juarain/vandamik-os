<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Input;

/**
 * Which raw materials can be ordered from which supplier (pabrik), and the standard price of each.
 *
 * The price belongs to one unit ("Rp2.500 per pcs"). A Request Order that uses another unit of the same item
 * gets the price converted with the unit factors. Request Orders copy name, unit and price when they are
 * saved, so changing the list here never changes an order that already exists.
 */
final class SupplierItems
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly ?Audit $audit = null,
    ) {
    }

    /** @return array<string, mixed> one supplier with its raw materials, for the settings page */
    public function get(int $supplierId): array
    {
        $this->actor->require('purchase.create');
        $s = $this->supplier($supplierId);

        return ['id' => (int) $s['id'], 'name' => $s['name'], 'status' => $s['status'], 'items' => array_values($this->map($supplierId, true))];
    }

    /**
     * Replaces the list of a supplier: [{item_id, unit_ref, price|null}]. A raw material left out is no longer
     * offered for new Request Orders. Orders, purchases and stock are not touched.
     */
    public function save(int $supplierId, array $data): array
    {
        $this->actor->require('master.manage', 'Anda tidak memiliki izin mengatur bahan supplier.');
        $s = $this->supplier($supplierId);
        $in = new Input($data);
        $raw = $in->list('items', false, 1000, 'Daftar bahan');
        $ids = array_values(array_unique(array_filter(array_map(static fn ($r): int => is_array($r) ? (int) ($r['item_id'] ?? 0) : 0, $raw))));
        $known = [];
        if ($ids !== []) {
            foreach ($this->db->all('SELECT id, name, status FROM inventory_items WHERE id IN (' . implode(',', $ids) . ')') as $r) {
                $known[(int) $r['id']] = $r;
            }
        }
        $options = (new Units($this->db))->optionsFor($ids);
        $before = $this->map($supplierId, true);
        $clean = [];
        foreach ($raw as $i => $r) {
            $field = 'items.' . $i;
            $line = new Input(is_array($r) ? $r : []);
            $itemId = $line->int('item_id', true, 1, PHP_INT_MAX, 'Bahan');
            $ref = $line->str('unit_ref', 24, true, 'Satuan');
            $price = $line->dec('price', 2, false, '0', false, '9999999999999', 'Harga estimasi');
            if (!$line->ok()) {
                try {
                    $line->done();
                } catch (ApiException $e) {
                    foreach ($e->details['fields'] ?? [] as $k => $msg) {
                        $in->error($field . '.' . $k, (string) $msg);
                    }
                }
                continue;
            }
            if (!isset($known[$itemId]) || ($known[$itemId]['status'] !== 'active' && !isset($before[$itemId]))) {
                $in->error($field . '.item_id', 'Bahan tidak ditemukan atau sudah nonaktif.');
                continue;
            }
            if (isset($clean[$itemId])) {
                $in->error($field . '.item_id', $known[$itemId]['name'] . ' dipilih dua kali.');
                continue;
            }
            $unit = null;
            foreach ($options[$itemId] ?? [] as $o) {
                $unit = $o['ref'] === $ref ? $o : $unit;
            }
            if ($unit === null && ($before[$itemId]['unit_ref'] ?? null) === $ref) {
                $unit = ['ref' => $ref, 'label' => $before[$itemId]['unit_label'], 'factor' => $before[$itemId]['unit_factor']];
            }
            if ($unit === null) {
                $in->error($field . '.unit_ref', 'Satuan tidak valid untuk ' . $known[$itemId]['name'] . '.');
                continue;
            }
            $clean[$itemId] = [
                'unit_ref' => $unit['ref'],
                'unit_label' => $unit['label'],
                'unit_factor' => Decimal::round((string) $unit['factor'], 6),
                'price' => $price !== null && Decimal::isPositive($price) ? $price : null,
            ];
        }
        $in->done();

        $this->db->transaction(function () use ($supplierId, $s, $clean, $known): void {
            $this->db->one('SELECT id FROM inventory_suppliers WHERE id = ? FOR UPDATE', [$supplierId]);
            $now = $this->map($supplierId, true);
            $changes = [];
            foreach (array_diff_key($now, $clean) as $itemId => $old) {
                $this->db->run('DELETE FROM inventory_supplier_items WHERE supplier_id = ? AND item_id = ?', [$supplierId, $itemId]);
                $changes[] = ['item' => $old['item_name'], 'change' => 'dilepas'];
            }
            foreach ($clean as $itemId => $c) {
                $old = $now[$itemId] ?? null;
                if ($old !== null && $old['unit_ref'] === $c['unit_ref'] && self::samePrice($old['price'], $c['price'])) {
                    continue;
                }
                $this->db->run(
                    'INSERT INTO inventory_supplier_items (supplier_id, item_id, unit_ref, unit_label, unit_factor, price, updated_by, updated_by_name)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE unit_ref = VALUES(unit_ref), unit_label = VALUES(unit_label), unit_factor = VALUES(unit_factor),
                        price = VALUES(price), updated_by = VALUES(updated_by), updated_by_name = VALUES(updated_by_name), updated_at = CURRENT_TIMESTAMP',
                    [$supplierId, $itemId, $c['unit_ref'], $c['unit_label'], $c['unit_factor'], $c['price'], $this->actor->userId, $this->actor->name]
                );
                $changes[] = [
                    'item' => $known[$itemId]['name'],
                    'change' => $old === null ? 'ditambahkan' : 'harga diubah',
                    'from' => $old === null ? null : ($old['price'] ?? '-') . ' / ' . $old['unit_label'],
                    'to' => ($c['price'] === null ? '-' : Decimal::trim($c['price'])) . ' / ' . $c['unit_label'],
                ];
            }
            if ($changes !== []) {
                $this->audit?->record('supplier.items', 'supplier', $supplierId, (string) $s['name'], ['items' => array_slice($changes, 0, 100), 'total' => count($clean)]);
            }
        });

        return $this->get($supplierId);
    }

    /** @return array<int, array<string, mixed>> raw materials of one supplier, keyed by item id */
    public function map(int $supplierId, bool $includeInactive = false): array
    {
        return $this->maps([$supplierId], $includeInactive)[$supplierId] ?? [];
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int, array<int, array<string, mixed>>> supplier id → item id → link
     */
    public function maps(array $supplierIds, bool $includeInactive = false): array
    {
        if ($supplierIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT si.*, i.name AS item_name, i.status AS item_status, u.code AS base_unit FROM inventory_supplier_items si
             JOIN inventory_items i ON i.id = si.item_id JOIN inventory_units u ON u.id = i.base_unit_id
             WHERE si.supplier_id IN (' . implode(',', array_map('intval', $supplierIds)) . ')' . ($includeInactive ? '' : " AND i.status = 'active'") . ' ORDER BY i.name'
        ) as $r) {
            $out[(int) $r['supplier_id']][(int) $r['item_id']] = [
                'item_id' => (int) $r['item_id'],
                'item_name' => (string) $r['item_name'],
                'item_status' => (string) $r['item_status'],
                'base_unit' => (string) $r['base_unit'],
                'unit_ref' => (string) $r['unit_ref'],
                'unit_label' => (string) $r['unit_label'],
                'unit_factor' => Decimal::trim((string) $r['unit_factor']),
                'price' => $r['price'] === null ? null : Decimal::trim((string) $r['price']),
                'updated_at' => (string) $r['updated_at'],
                'updated_by' => $r['updated_by_name'],
            ];
        }

        return $out;
    }

    /** Standard price for another unit of the same item: "Rp2.500 / pcs" → "Rp50.000 / dus isi 20". null = no price set. */
    public static function priceFor(array $link, string $unitFactor): ?string
    {
        if ($link['price'] === null) {
            return null;
        }

        return Decimal::round(Decimal::div(Decimal::mul((string) $link['price'], $unitFactor, 6), (string) $link['unit_factor'], 6), 2);
    }

    private static function samePrice(?string $a, ?string $b): bool
    {
        return $a === null || $b === null ? $a === $b : Decimal::cmp($a, $b) === 0;
    }

    /** @return array<string, mixed> */
    private function supplier(int $id): array
    {
        return $this->db->one('SELECT id, name, status FROM inventory_suppliers WHERE id = ?', [$id]) ?? throw ApiException::notFound('Supplier tidak ditemukan.');
    }
}
