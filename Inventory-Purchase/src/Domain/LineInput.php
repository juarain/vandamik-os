<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Input;

/**
 * Validates the "bahan + jumlah + satuan + harga" lines shared by Request Orders and Purchases.
 * Errors are written onto the outer form as "lines.{index}.{field}" so the page can mark the row.
 */
final class LineInput
{
    /**
     * @param list<mixed> $rawLines
     * @param array<int, array<string, mixed>>|null $allowed SupplierItems::map(): only these raw materials may be chosen (null = any)
     * @return array{lines: list<array<string, mixed>>, subtotal: string}
     */
    public static function validate(Db $db, Input $in, array $rawLines, string $priceKey, bool $priceRequired, string $priceLabel, ?array $allowed = null): array
    {
        $units = new Units($db);
        $lines = [];
        $seen = [];
        $subtotal = '0.00';
        $itemIds = array_values(array_filter(array_map(static fn ($l) => is_array($l) ? (int) ($l['item_id'] ?? 0) : 0, $rawLines)));
        $items = [];
        if ($itemIds !== []) {
            foreach ($db->all(
                'SELECT i.id, i.name, i.status, u.code AS unit_code FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id
                 WHERE i.id IN (' . implode(',', array_map('intval', $itemIds)) . ')'
            ) as $row) {
                $items[(int) $row['id']] = $row;
            }
        }
        foreach ($rawLines as $index => $raw) {
            $field = 'lines.' . $index;
            if (!is_array($raw)) {
                $in->error($field . '.item_id', 'Baris tidak valid.');
                continue;
            }
            $line = new Input($raw);
            $itemId = $line->int('item_id', true, 1, PHP_INT_MAX, 'Bahan');
            $qty = $line->dec('qty', 4, true, '0', true, '99999999999', 'Jumlah');
            $price = $line->dec($priceKey, 2, $priceRequired, '0', false, '9999999999999', $priceLabel) ?? '0.00';
            $unitRef = $line->str('unit_ref', 24, true, 'Satuan');
            $lineNotes = $line->str('notes', 255, false, 'Catatan');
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
            $item = $items[$itemId] ?? null;
            if ($item === null || $item['status'] !== 'active') {
                $in->error($field . '.item_id', 'Bahan tidak ditemukan atau sudah nonaktif.');
                continue;
            }
            if ($allowed !== null && !isset($allowed[$itemId])) {
                $in->error($field . '.item_id', $item['name'] . ' tidak terdaftar pada supplier yang dipilih.');
                continue;
            }
            if (isset($seen[$itemId])) {
                $in->error($field . '.item_id', $item['name'] . ' sudah ada di baris ' . ($seen[$itemId] + 1) . '. Gabungkan jumlahnya di satu baris.');
                continue;
            }
            $seen[$itemId] = $index;
            $unit = $units->resolve($itemId, (string) $unitRef);
            if ($unit === null) {
                $in->error($field . '.unit_ref', 'Satuan tidak valid untuk ' . $item['name'] . '.');
                continue;
            }
            $qtyBase = Decimal::mul((string) $qty, $unit['factor'], 4);
            if (!Decimal::isPositive($qtyBase)) {
                $in->error($field . '.qty', 'Jumlah terlalu kecil untuk satuan ini.');
                continue;
            }
            $lineSubtotal = Decimal::mul((string) $qty, (string) $price, 2);
            $subtotal = Decimal::add($subtotal, $lineSubtotal, 2);
            $lines[] = [
                'item_id' => $itemId,
                'item_name' => $item['name'],
                'base_unit_code' => $item['unit_code'],
                'unit_label' => $unit['label'],
                'unit_ref' => $unit['ref'],
                'unit_factor' => Decimal::round($unit['factor'], 6),
                'qty' => $qty,
                'qty_base' => $qtyBase,
                'price' => $price,
                'subtotal' => $lineSubtotal,
                'notes' => $lineNotes,
            ];
        }

        return ['lines' => $lines, 'subtotal' => $subtotal];
    }

    /**
     * Supplier OR shop name. $required=false lets a Request Order have neither.
     *
     * @return array{supplier_id: ?int, supplier_name: ?string, store_name: ?string}
     */
    public static function seller(Db $db, Input $in, bool $required): array
    {
        $supplierId = $in->int('supplier_id', false, 1, PHP_INT_MAX, 'Supplier');
        $storeName = $in->str('store_name', 120, false, 'Nama toko');
        $supplierName = null;
        if ($supplierId !== null) {
            $supplier = $db->one('SELECT id, name, status FROM inventory_suppliers WHERE id = ?', [$supplierId]);
            if ($supplier === null || $supplier['status'] !== 'active') {
                $in->error('supplier_id', 'Supplier tidak ditemukan atau sudah nonaktif.');
            } else {
                $supplierName = (string) $supplier['name'];
                $storeName = null;
            }
        } elseif ($storeName !== null) {
            if (!(bool) (Settings::all($db)['allow_unregistered_store'] ?? true)) {
                $in->error('supplier_id', 'Pilih supplier dari daftar. Pembelian dari toko yang belum terdaftar dimatikan Owner.');
            }
        } elseif ($required) {
            $in->error('supplier_id', 'Pilih supplier atau tulis nama toko.');
        }

        return ['supplier_id' => $supplierId, 'supplier_name' => $supplierName, 'store_name' => $storeName];
    }
}
