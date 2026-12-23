<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;

/**
 * Unit conversion rules.
 *
 * - Every item has ONE base unit; all stock and BOM quantities are stored in it.
 * - A purchase may use any active unit of the same dimension (kg ↔ gram,
 *   liter ↔ ml) or an item-specific package ("Pack isi 20").
 * - Units of different dimensions (gram ↔ pcs) are never converted.
 *
 * Unit references sent by the browser: "u:<inventory_units.id>" or "i:<inventory_item_units.id>".
 */
final class Units
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Purchase units allowed for each item.
     *
     * @param list<int> $itemIds
     * @return array<int, list<array{ref: string, label: string, factor: string, is_base: bool}>>
     */
    public function optionsFor(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $items = $this->db->all(
            "SELECT i.id, i.base_unit_id, u.dimension, u.factor AS base_factor
             FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id
             WHERE i.id IN ($placeholders)",
            $itemIds
        );
        $units = $this->db->all("SELECT id, code, name, dimension, factor, status FROM inventory_units ORDER BY dimension, factor, code");
        $custom = $this->db->all(
            "SELECT id, item_id, name, factor FROM inventory_item_units WHERE status = 'active' AND item_id IN ($placeholders) ORDER BY factor, name",
            $itemIds
        );

        $out = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $options = [];
            foreach ($units as $unit) {
                if ($unit['dimension'] !== $item['dimension']) {
                    continue;
                }
                $isBase = (int) $unit['id'] === (int) $item['base_unit_id'];
                if (!$isBase && $unit['status'] !== 'active') {
                    continue;
                }
                $options[] = [
                    'ref' => 'u:' . $unit['id'],
                    'label' => (string) $unit['code'],
                    'factor' => Decimal::trim(Decimal::div((string) $unit['factor'], (string) $item['base_factor'], 6)),
                    'is_base' => $isBase,
                ];
            }
            $out[$id] = $options;
        }
        foreach ($custom as $row) {
            $out[(int) $row['item_id']][] = [
                'ref' => 'i:' . $row['id'],
                'label' => (string) $row['name'],
                'factor' => Decimal::trim(Decimal::round((string) $row['factor'], 6)),
                'is_base' => false,
            ];
        }

        // Base unit first, then the rest by size.
        foreach ($out as &$options) {
            usort($options, static fn (array $a, array $b): int => [$b['is_base'], (float) $a['factor']] <=> [$a['is_base'], (float) $b['factor']]);
        }

        return $out;
    }

    /** @return array{ref: string, label: string, factor: string, is_base: bool}|null */
    public function resolve(int $itemId, string $ref): ?array
    {
        foreach ($this->optionsFor([$itemId])[$itemId] ?? [] as $option) {
            if ($option['ref'] === $ref) {
                return $option;
            }
        }

        return null;
    }
}
