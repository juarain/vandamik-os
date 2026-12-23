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

/**
 * Master data: categories, units, raw materials (items) and suppliers.
 * Reading is open to anyone who can see stock; changing needs "master.manage".
 * Anything that already appears in history is archived, never deleted.
 */
final class MasterService
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    // ================================================================ categories

    public function categories(): array
    {
        $this->actor->require('stock.view');

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'sort_order' => (int) $r['sort_order'],
            'status' => $r['status'],
            'item_count' => (int) $r['item_count'],
        ], $this->db->all(
            'SELECT c.*, (SELECT COUNT(*) FROM inventory_items i WHERE i.category_id = c.id) AS item_count
             FROM inventory_categories c ORDER BY c.sort_order, c.name'
        ));
    }

    public function saveCategory(array $data, ?int $id = null): array
    {
        $this->actor->require('master.manage');
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama kategori');
        // No "display order" to fill in: the list keeps the order in which categories were made.
        $sort = $in->int('sort_order', false, -9999, 9999);
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        $in->done();

        try {
            if ($id === null) {
                $sort ??= 10 + (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) FROM inventory_categories');
                $id = $this->db->insert('INSERT INTO inventory_categories (name, sort_order, status) VALUES (?, ?, ?)', [$name, $sort, $status]);
                $this->audit->record('category.created', 'category', $id, $name);
            } else {
                $row = $this->find('inventory_categories', $id, 'Kategori');
                $sort ??= (int) $row['sort_order'];
                $this->db->run('UPDATE inventory_categories SET name = ?, sort_order = ?, status = ? WHERE id = ?', [$name, $sort, $status, $id]);
                $this->audit->record('category.updated', 'category', $id, $name);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama kategori sudah dipakai.']) : $e;
        }

        return ['id' => $id];
    }

    /**
     * Decides which raw materials belong to a category: the ones listed move in, the ones that were in it
     * and are no longer listed become "Tanpa kategori". Stock and history are not touched.
     */
    public function assignCategoryItems(int $id, array $data): array
    {
        $this->actor->require('master.manage');
        $ids = $data['item_ids'] ?? null;
        if (!is_array($ids) || count($ids) > 2000) {
            throw ApiException::validation(['item_ids' => 'Daftar bahan tidak valid.']);
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : 0, $ids))));

        return $this->db->transaction(function () use ($id, $ids): array {
            $row = $this->find('inventory_categories', $id, 'Kategori');
            $now = array_map(static fn (array $r): int => (int) $r['id'], $this->db->all('SELECT id FROM inventory_items WHERE category_id = ?', [$id]));
            $in = array_diff($ids, $now);
            $out = array_diff($now, $ids);
            foreach (array_chunk(array_values($in), 200) as $part) {
                $this->db->run('UPDATE inventory_items SET category_id = ? WHERE id IN (' . implode(',', array_fill(0, count($part), '?')) . ')', [$id, ...$part]);
            }
            foreach (array_chunk(array_values($out), 200) as $part) {
                $this->db->run('UPDATE inventory_items SET category_id = NULL WHERE id IN (' . implode(',', array_fill(0, count($part), '?')) . ')', $part);
            }
            if ($in !== [] || $out !== []) {
                $this->audit->record('category.items', 'category', $id, (string) $row['name'], ['masuk' => count($in), 'keluar' => count($out)]);
            }

            return ['id' => $id, 'item_count' => (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_items WHERE category_id = ?', [$id])];
        });
    }

    /** With $release, materials still in the category become "Tanpa kategori" first. */
    public function deleteCategory(int $id, bool $release = false): array
    {
        $this->actor->require('master.manage');
        $row = $this->find('inventory_categories', $id, 'Kategori');
        $used = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_items WHERE category_id = ?', [$id]);
        if ($used > 0 && !$release) {
            throw ApiException::conflict('Kategori masih dipakai bahan baku. Pindahkan bahannya atau nonaktifkan kategori.', 'category_in_use');
        }
        $this->db->transaction(function () use ($id): void {
            $this->db->run('UPDATE inventory_items SET category_id = NULL WHERE category_id = ?', [$id]);
            $this->db->run('DELETE FROM inventory_categories WHERE id = ?', [$id]);
        });
        $this->audit->record('category.deleted', 'category', $id, (string) $row['name']);

        return ['deleted' => true];
    }

    // ================================================================ units

    public function units(): array
    {
        $this->actor->require('stock.view');

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'code' => $r['code'],
            'name' => $r['name'],
            'dimension' => $r['dimension'],
            'factor' => Decimal::trim((string) $r['factor']),
            'is_system' => (bool) $r['is_system'],
            'status' => $r['status'],
            'in_use' => (int) $r['in_use'] > 0,
        ], $this->db->all(
            "SELECT u.*, (SELECT COUNT(*) FROM inventory_items i WHERE i.base_unit_id = u.id)
                        + (SELECT COUNT(*) FROM inventory_purchase_items p WHERE p.unit_ref = CONCAT('u:', u.id)) AS in_use
             FROM inventory_units u ORDER BY FIELD(u.dimension, 'mass', 'volume', 'count'), u.factor, u.code"
        ));
    }

    public function saveUnit(array $data, ?int $id = null): array
    {
        $this->actor->require('master.manage');
        $in = new Input($data);
        $code = $in->str('code', 16, true, 'Kode satuan');
        $name = $in->str('name', 40, true, 'Nama satuan');
        $dimension = $in->enum('dimension', ['mass', 'volume', 'count'], null, 'Jenis satuan');
        $factor = $in->dec('factor', 6, true, '0', true, '1000000000', 'Nilai konversi');
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        if ($code !== null && preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,15}$/', $code) !== 1) {
            $in->error('code', 'Kode hanya huruf/angka tanpa spasi, contoh: ons.');
        }
        $in->done();

        try {
            if ($id === null) {
                $id = $this->db->insert(
                    'INSERT INTO inventory_units (code, name, dimension, factor, status) VALUES (?, ?, ?, ?, ?)',
                    [strtolower((string) $code), $name, $dimension, $factor, $status]
                );
                $this->audit->record('unit.created', 'unit', $id, (string) $code, ['dimension' => $dimension, 'factor' => $factor]);
            } else {
                $unit = $this->find('inventory_units', $id, 'Satuan');
                if ((bool) $unit['is_system']) {
                    throw ApiException::forbidden('Satuan bawaan (g, kg, ml, l, pcs) tidak dapat diubah.', 'unit_system');
                }
                $inUse = $this->unitInUse($id);
                if ($inUse && ($unit['dimension'] !== $dimension || Decimal::cmp((string) $unit['factor'], (string) $factor) !== 0)) {
                    throw ApiException::conflict('Satuan sudah dipakai, jenis dan nilai konversinya tidak dapat diubah agar riwayat tetap benar.', 'unit_in_use');
                }
                $this->db->run(
                    'UPDATE inventory_units SET code = ?, name = ?, dimension = ?, factor = ?, status = ? WHERE id = ?',
                    [strtolower((string) $code), $name, $dimension, $factor, $status, $id]
                );
                $this->audit->record('unit.updated', 'unit', $id, (string) $code);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['code' => 'Kode satuan sudah dipakai.']) : $e;
        }

        return ['id' => $id];
    }

    public function deleteUnit(int $id): array
    {
        $this->actor->require('master.manage');
        $unit = $this->find('inventory_units', $id, 'Satuan');
        if ((bool) $unit['is_system'] || $this->unitInUse($id)) {
            throw ApiException::conflict('Satuan ini bawaan atau sudah dipakai. Nonaktifkan saja.', 'unit_in_use');
        }
        $this->db->run('DELETE FROM inventory_units WHERE id = ?', [$id]);
        $this->audit->record('unit.deleted', 'unit', $id, (string) $unit['code']);

        return ['deleted' => true];
    }

    private function unitInUse(int $id): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_items WHERE base_unit_id = ?', [$id]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_purchase_items WHERE unit_ref = ?', ['u:' . $id]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_supplier_items WHERE unit_ref = ?', ['u:' . $id]) > 0;
    }

    // ================================================================ items (raw materials)

    public function items(?string $search, bool $includeInactive): array
    {
        $this->actor->require('stock.view');
        $where = [];
        $params = [];
        if (!$includeInactive || !$this->actor->can('master.manage')) {
            $where[] = "i.status = 'active'";
        }
        if ($search !== null) {
            $where[] = '(i.name LIKE ? OR i.sku LIKE ?)';
            $params[] = Support::like($search);
            $params[] = Support::like($search);
        }
        $rows = $this->db->all(
            'SELECT i.*, c.name AS category_name, u.code AS unit_code, u.name AS unit_name, u.dimension,
                    COALESCE(b.on_hand, 0) AS on_hand
             FROM inventory_items i
             JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id
             LEFT JOIN ' . Outlet::stock() . ' b ON b.item_id = i.id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY i.name',
            $params
        );
        $units = (new Units($this->db))->optionsFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'sku' => $r['sku'],
            'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
            'category_name' => $r['category_name'],
            'base_unit_id' => (int) $r['base_unit_id'],
            'unit_code' => $r['unit_code'],
            'unit_name' => $r['unit_name'],
            'dimension' => $r['dimension'],
            'min_stock' => Decimal::trim((string) $r['min_stock']),
            'on_hand' => Decimal::trim((string) $r['on_hand']),
            'status' => $r['status'],
            'notes' => $r['notes'],
            'purchase_units' => $units[(int) $r['id']] ?? [],
        ], $rows);
    }

    public function saveItem(array $data, ?int $id = null): array
    {
        $this->actor->require('master.manage');
        $in = new Input($data);
        $name = $in->str('name', 120, true, 'Nama bahan');
        $sku = $in->str('sku', 40, false, 'Kode/SKU');
        $categoryId = $in->int('category_id', false, 1, 65535, 'Kategori');
        $unitId = $in->int('base_unit_id', true, 1, 65535, 'Satuan dasar');
        $min = $in->dec('min_stock', 4, false, '0', false, '99999999999999', 'Batas minimum') ?? '0.0000';
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        $notes = $in->str('notes', 500, false, 'Catatan');
        $opening = $id === null ? $in->dec('opening_stock', 4, false, '0', false, '99999999999999', 'Stok awal') : null;
        if ($unitId !== null && $this->db->one("SELECT id FROM inventory_units WHERE id = ? AND status = 'active'", [$unitId]) === null) {
            $in->error('base_unit_id', 'Satuan tidak ditemukan atau nonaktif.');
        }
        if ($categoryId !== null && $this->db->one('SELECT id FROM inventory_categories WHERE id = ?', [$categoryId]) === null) {
            $in->error('category_id', 'Kategori tidak ditemukan.');
        }
        if ($opening !== null && Decimal::isPositive($opening) && !$this->actor->can('stock.adjust')) {
            $in->error('opening_stock', 'Anda tidak memiliki izin mengisi stok awal.');
        }
        $in->done();

        try {
            return $this->db->transaction(function () use ($id, $name, $sku, $categoryId, $unitId, $min, $status, $notes, $opening): array {
                if ($id === null) {
                    $id = $this->db->insert(
                        'INSERT INTO inventory_items (sku, name, category_id, base_unit_id, min_stock, status, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$sku, $name, $categoryId, $unitId, $min, $status, $notes, $this->actor->userId]
                    );
                    $this->db->run('INSERT INTO inventory_stock_balances (outlet_id, item_id, on_hand) VALUES (?, ?, 0)', [(int) Outlet::current()['id'], $id]);
                    $this->audit->record('item.created', 'item', $id, $name, ['min_stock' => $min]);

                    if ($opening !== null && Decimal::isPositive($opening)) {
                        (new StockService($this->db, $this->actor, $this->audit))->postAdjustment(
                            $id,
                            $opening,
                            'opening',
                            'Stok awal saat bahan dibuat',
                            'opening-item-' . $id
                        );
                    }

                    return ['id' => $id];
                }

                $item = $this->db->one('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE', [$id]);
                if ($item === null) {
                    throw ApiException::notFound('Bahan baku tidak ditemukan.');
                }
                if ((int) $item['base_unit_id'] !== $unitId && $this->itemHasHistory($id)) {
                    throw ApiException::validation(['base_unit_id' => 'Satuan dasar tidak dapat diubah karena bahan sudah punya riwayat stok, pembelian, harga supplier, atau resep POS.']);
                }
                $this->db->run(
                    'UPDATE inventory_items SET sku = ?, name = ?, category_id = ?, base_unit_id = ?, min_stock = ?, status = ?, notes = ? WHERE id = ?',
                    [$sku, $name, $categoryId, $unitId, $min, $status, $notes, $id]
                );
                $changes = [];
                foreach (['name' => $name, 'sku' => $sku, 'min_stock' => $min, 'status' => $status, 'base_unit_id' => $unitId, 'category_id' => $categoryId] as $key => $value) {
                    $old = $item[$key];
                    $same = $key === 'min_stock' ? Decimal::cmp((string) $old, (string) $value) === 0 : (string) $old === (string) $value;
                    if (!$same) {
                        $changes[$key] = ['from' => $old, 'to' => $value];
                    }
                }
                $this->audit->record('item.updated', 'item', $id, $name, $changes);

                return ['id' => $id];
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                $field = str_contains($e->getMessage(), 'sku') ? 'sku' : 'name';
                throw ApiException::validation([$field => $field === 'sku' ? 'Kode/SKU sudah dipakai bahan lain.' : 'Nama bahan sudah ada. Gunakan bahan yang sudah ada atau beri nama berbeda.']);
            }
            throw $e;
        }
    }

    public function setItemStatus(int $id, string $status): array
    {
        $this->actor->require('master.manage');
        $item = $this->find('inventory_items', $id, 'Bahan baku');
        $this->db->run('UPDATE inventory_items SET status = ? WHERE id = ?', [$status, $id]);
        $this->audit->record($status === 'active' ? 'item.restored' : 'item.archived', 'item', $id, (string) $item['name']);

        return ['id' => $id, 'status' => $status];
    }

    public function saveItemUnit(int $itemId, array $data, ?int $unitId = null): array
    {
        $this->actor->require('master.manage');
        $item = $this->find('inventory_items', $itemId, 'Bahan baku');
        $in = new Input($data);
        $name = $in->str('name', 40, true, 'Nama kemasan');
        $factor = $in->dec('factor', 6, true, '0', true, '1000000000', 'Isi per kemasan');
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        $in->done();

        try {
            if ($unitId === null) {
                $unitId = $this->db->insert('INSERT INTO inventory_item_units (item_id, name, factor, status) VALUES (?, ?, ?, ?)', [$itemId, $name, $factor, $status]);
            } else {
                $row = $this->db->one('SELECT * FROM inventory_item_units WHERE id = ? AND item_id = ?', [$unitId, $itemId]);
                if ($row === null) {
                    throw ApiException::notFound('Kemasan tidak ditemukan.');
                }
                $used = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_purchase_items WHERE unit_ref = ?', ['i:' . $unitId]) > 0
                    || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_supplier_items WHERE unit_ref = ?', ['i:' . $unitId]) > 0;
                if ($used && Decimal::cmp((string) $row['factor'], (string) $factor) !== 0) {
                    throw ApiException::conflict('Kemasan sudah dipakai di pembelian atau harga supplier, isi per kemasan tidak dapat diubah. Buat kemasan baru.', 'item_unit_in_use');
                }
                $this->db->run('UPDATE inventory_item_units SET name = ?, factor = ?, status = ? WHERE id = ?', [$name, $factor, $status, $unitId]);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama kemasan sudah ada untuk bahan ini.']) : $e;
        }
        $this->audit->record('item_unit.saved', 'item', $itemId, (string) $item['name'], ['unit' => $name, 'factor' => $factor, 'status' => $status]);

        return ['id' => $unitId];
    }

    private function itemHasHistory(int $id): bool
    {
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM inventory_stock_movements WHERE item_id = ?', [$id]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_purchase_items WHERE item_id = ?', [$id]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_request_order_items WHERE item_id = ?', [$id]) > 0
            || (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_supplier_items WHERE item_id = ?', [$id]) > 0) {
            return true;
        }
        // POS recipes (BOM) store quantities in this item's base unit.
        try {
            return (int) $this->db->scalar('SELECT COUNT(*) FROM pos_recipe_items WHERE inventory_item_id = ?', [$id]) > 0;
        } catch (\PDOException) {
            return false; // POS not installed (yet)
        }
    }

    // ================================================================ suppliers

    public function suppliers(bool $includeInactive): array
    {
        $this->actor->require('purchase.create');
        $canManage = $this->actor->can('master.manage');
        $rows = $this->db->all(
            "SELECT s.*,
                    (SELECT COUNT(*) FROM inventory_supplier_items si JOIN inventory_items i ON i.id = si.item_id WHERE si.supplier_id = s.id AND i.status = 'active') AS item_count,
                    (SELECT COUNT(*) FROM inventory_purchases p WHERE p.supplier_id = s.id AND p.status NOT IN ('draft','cancelled','rejected')) AS purchase_count,
                    (SELECT MAX(p.purchase_date) FROM inventory_purchases p WHERE p.supplier_id = s.id AND p.status NOT IN ('draft','cancelled','rejected')) AS last_purchase
             FROM inventory_suppliers s"
            . ($includeInactive && $canManage ? '' : " WHERE s.status = 'active'")
            . ' ORDER BY s.name'
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'phone' => $r['phone'],
            'address' => $canManage ? $r['address'] : null,
            'notes' => $canManage ? $r['notes'] : null,
            'status' => $r['status'],
            'item_count' => (int) $r['item_count'],
            'purchase_count' => $canManage ? (int) $r['purchase_count'] : null,
            'last_purchase' => $canManage ? $r['last_purchase'] : null,
        ], $rows);
    }

    public function saveSupplier(array $data, ?int $id = null): array
    {
        $this->actor->require('master.manage');
        $in = new Input($data);
        $name = $in->str('name', 120, true, 'Nama supplier');
        $phone = $in->str('phone', 30, false, 'Nomor telepon');
        $address = $in->str('address', 255, false, 'Alamat');
        $notes = $in->str('notes', 500, false, 'Catatan');
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        if ($phone !== null && preg_match('/^[0-9+()\-\s.]{5,30}$/', $phone) !== 1) {
            $in->error('phone', 'Nomor telepon hanya boleh angka, spasi, +, -, ( ).');
        }
        $in->done();

        try {
            if ($id === null) {
                $id = $this->db->insert(
                    'INSERT INTO inventory_suppliers (name, phone, address, notes, status) VALUES (?, ?, ?, ?, ?)',
                    [$name, $phone, $address, $notes, $status]
                );
                $this->audit->record('supplier.created', 'supplier', $id, $name);
            } else {
                $this->find('inventory_suppliers', $id, 'Supplier');
                $this->db->run(
                    'UPDATE inventory_suppliers SET name = ?, phone = ?, address = ?, notes = ?, status = ? WHERE id = ?',
                    [$name, $phone, $address, $notes, $status, $id]
                );
                $this->audit->record('supplier.updated', 'supplier', $id, $name, ['status' => $status]);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama supplier sudah ada.']) : $e;
        }

        return ['id' => $id];
    }

    /** @return array<string, mixed> */
    private function find(string $table, int $id, string $label): array
    {
        return $this->db->one("SELECT * FROM {$table} WHERE id = ?", [$id])
            ?? throw ApiException::notFound($label . ' tidak ditemukan.');
    }
}
