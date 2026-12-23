<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Input;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Support;
use VanDamik\Pos\Core\Upload;

/** Backoffice: categories, products, variants, add-on groups/items, category rules and recipes (BOM). */
final class MenuAdmin
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly string $photoDir,
    ) {
    }

    // ================================================================ categories

    public function categories(): array
    {
        $this->actor->require('catalog.manage');
        $groups = [];
        foreach ($this->db->all('SELECT category_id, group_id FROM pos_category_addon_groups') as $r) {
            $groups[(int) $r['category_id']][] = (int) $r['group_id'];
        }

        return array_map(static fn (array $c): array => [
            'id' => (int) $c['id'],
            'name' => $c['name'],
            'sort_order' => (int) $c['sort_order'],
            'status' => $c['status'],
            'product_count' => (int) $c['product_count'],
            'group_ids' => $groups[(int) $c['id']] ?? [],
        ], $this->db->all(
            "SELECT c.*, (SELECT COUNT(*) FROM pos_products p WHERE p.category_id = c.id AND p.status = 'active') AS product_count
             FROM pos_categories c ORDER BY c.status = 'archived', c.sort_order, c.name"
        ));
    }

    public function saveCategory(array $data, ?int $id = null): array
    {
        $this->actor->require('catalog.manage');
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama kategori');
        $in->done();
        try {
            if ($id === null) {
                $id = $this->db->insert('INSERT INTO pos_categories (name, sort_order) VALUES (?, ?)', [$name, $this->nextSort('pos_categories')]);
                $this->audit->record('category.created', 'category', $id, $name);
            } else {
                $this->find('pos_categories', $id, 'Kategori');
                $this->db->run('UPDATE pos_categories SET name = ? WHERE id = ?', [$name, $id]);
                $this->audit->record('category.updated', 'category', $id, $name);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama kategori sudah dipakai.']) : $e;
        }

        return ['id' => $id];
    }

    public function setCategoryStatus(int $id, string $status): array
    {
        $this->actor->require('catalog.manage');
        $c = $this->find('pos_categories', $id, 'Kategori');
        $this->db->run('UPDATE pos_categories SET status = ? WHERE id = ?', [$status, $id]);
        $this->audit->record('category.' . ($status === 'active' ? 'restored' : 'archived'), 'category', $id, (string) $c['name']);

        return ['id' => $id, 'status' => $status];
    }

    public function deleteCategory(int $id): array
    {
        $this->actor->require('catalog.manage');
        $c = $this->find('pos_categories', $id, 'Kategori');
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM pos_products WHERE category_id = ?', [$id]) > 0) {
            throw ApiException::conflict('Kategori masih dipakai produk. Arsipkan saja, atau pindahkan produknya.', 'category_in_use');
        }
        $this->db->run('DELETE FROM pos_categories WHERE id = ?', [$id]);
        $this->audit->record('category.deleted', 'category', $id, (string) $c['name']);

        return ['deleted' => true];
    }

    public function reorderCategories(array $data): array
    {
        $this->actor->require('catalog.manage');
        $ids = array_values(array_filter(array_map('intval', (array) ($data['ids'] ?? []))));
        $this->db->transaction(function () use ($ids): void {
            foreach ($ids as $i => $id) {
                $this->db->run('UPDATE pos_categories SET sort_order = ? WHERE id = ?', [($i + 1) * 10, $id]);
            }
        });

        return ['ok' => true];
    }

    /** Which add-on groups apply to every product in the category. */
    public function setCategoryGroups(int $categoryId, array $data): array
    {
        $this->actor->require('catalog.manage');
        $c = $this->find('pos_categories', $categoryId, 'Kategori');
        $ids = $this->validGroupIds((array) ($data['group_ids'] ?? []));
        $this->db->transaction(function () use ($categoryId, $ids): void {
            $this->db->run('DELETE FROM pos_category_addon_groups WHERE category_id = ?', [$categoryId]);
            foreach ($ids as $gid) {
                $this->db->run('INSERT INTO pos_category_addon_groups (category_id, group_id) VALUES (?, ?)', [$categoryId, $gid]);
            }
        });
        $this->audit->record('category.addon_groups', 'category', $categoryId, (string) $c['name'], ['group_ids' => $ids]);

        return ['group_ids' => $ids];
    }

    // ================================================================ products

    public function products(?string $search, ?int $categoryId, bool $archived): array
    {
        $this->actor->require('catalog.manage');
        $where = [$archived ? "p.status = 'archived'" : "p.status = 'active'"];
        $params = [];
        if ($search !== null) {
            $where[] = 'p.name LIKE ?';
            $params[] = Support::like($search);
        }
        if ($categoryId !== null) {
            $where[] = 'p.category_id = ?';
            $params[] = $categoryId;
        }
        $rows = $this->db->all(
            'SELECT p.*, ' . Catalog::onSale() . ' AS on_sale, c.name AS category_name,
                    (SELECT COUNT(*) FROM pos_product_variants v WHERE v.product_id = p.id AND v.status = \'active\') AS variant_count,
                    (SELECT MIN(v.price) FROM pos_product_variants v WHERE v.product_id = p.id AND v.status = \'active\') AS min_price,
                    (SELECT MAX(v.price) FROM pos_product_variants v WHERE v.product_id = p.id AND v.status = \'active\') AS max_price,
                    (SELECT COUNT(*) FROM pos_recipe_items r WHERE r.product_id = p.id) AS recipe_count,
                    (SELECT COUNT(*) FROM pos_product_variants v WHERE v.product_id = p.id AND v.status = \'active\'
                        AND NOT EXISTS (SELECT 1 FROM pos_recipe_items r WHERE r.variant_id = v.id)) AS variants_without_bom
             FROM pos_products p LEFT JOIN pos_categories c ON c.id = p.category_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY p.is_featured DESC, c.sort_order, p.name',
            $params
        );

        return array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'category_id' => $p['category_id'] === null ? null : (int) $p['category_id'],
            'category_name' => $p['category_name'],
            'photo' => $p['photo'],
            'has_variants' => (bool) $p['has_variants'],
            'price' => $p['price'] !== null ? Decimal::trim((string) $p['price']) : null,
            'min_price' => $p['min_price'] !== null ? Decimal::trim((string) $p['min_price']) : null,
            'max_price' => $p['max_price'] !== null ? Decimal::trim((string) $p['max_price']) : null,
            'variant_count' => (int) $p['variant_count'],
            'is_available' => (bool) $p['on_sale'],
            'is_featured' => (bool) $p['is_featured'],
            'status' => $p['status'],
            'bom_missing' => (bool) $p['has_variants'] ? (int) $p['variants_without_bom'] > 0 : (int) $p['recipe_count'] === 0,
        ], $rows);
    }

    public function product(int $id): array
    {
        $this->actor->require('catalog.manage');
        $p = $this->find('pos_products', $id, 'Produk');
        $catalog = new Catalog($this->db);
        $variants = $this->db->all("SELECT * FROM pos_product_variants WHERE product_id = ? AND status <> 'archived' ORDER BY sort_order, price, name", [$id]);
        $vRecipes = $catalog->recipes('variant', array_map(static fn (array $v): int => (int) $v['id'], $variants));
        $overrides = ['include' => [], 'exclude' => []];
        foreach ($this->db->all('SELECT group_id, mode FROM pos_product_addon_overrides WHERE product_id = ?', [$id]) as $o) {
            $overrides[$o['mode']][] = (int) $o['group_id'];
        }

        return [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'category_id' => $p['category_id'] === null ? null : (int) $p['category_id'],
            'description' => $p['description'],
            'photo' => $p['photo'],
            'sku' => $p['sku'],
            'has_variants' => (bool) $p['has_variants'],
            'price' => $p['price'] !== null ? Decimal::trim((string) $p['price']) : null,
            'is_available' => (bool) $this->db->scalar('SELECT ' . Catalog::onSale() . ' FROM pos_products p WHERE p.id = ?', [$id]),
            'is_featured' => (bool) $p['is_featured'],
            'status' => $p['status'],
            'recipe' => $catalog->recipes('product', [$id])[$id] ?? [],
            'variants' => array_map(static fn (array $v): array => [
                'id' => (int) $v['id'],
                'name' => $v['name'],
                'price' => Decimal::trim((string) $v['price']),
                'sku' => $v['sku'],
                'status' => $v['status'],
                'sort_order' => (int) $v['sort_order'],
                'recipe' => $vRecipes[(int) $v['id']] ?? [],
            ], $variants),
            'overrides' => $overrides,
            'addon_preview' => $catalog->groupPreview($id),
        ];
    }

    public function saveProduct(array $data, ?int $id = null): array
    {
        $this->actor->require('catalog.manage');
        $in = new Input($data);
        $name = $in->str('name', 120, true, 'Nama produk');
        $categoryId = $in->int('category_id', false, 1, 65535, 'Kategori');
        $description = $in->str('description', 500, false, 'Deskripsi');
        $sku = $in->str('sku', 40, false, 'SKU');
        $hasVariants = $in->bool('has_variants');
        $price = $in->dec('price', 2, !$hasVariants, '0', false, '999999999', 'Harga jual');
        $featured = $in->bool('is_featured');
        $confirmDuplicate = $in->bool('confirm_duplicate');
        $variants = $id === null && $hasVariants ? $in->list('variants', true, 30, 'Variasi') : [];
        if ($categoryId !== null && $this->db->one("SELECT id FROM pos_categories WHERE id = ? AND status = 'active'", [$categoryId]) === null) {
            $in->error('category_id', 'Kategori tidak ditemukan atau diarsipkan.');
        }
        $cleanVariants = [];
        foreach ($variants as $i => $v) {
            $vin = new Input(is_array($v) ? $v : []);
            $vName = $vin->str('name', 80, true, 'Nama variasi');
            $vPrice = $vin->dec('price', 2, true, '0', false, '999999999', 'Harga variasi');
            if (!$vin->ok()) {
                $in->error("variants.$i", 'Lengkapi nama dan harga variasi ke-' . ($i + 1) . '.');
                continue;
            }
            $cleanVariants[] = ['name' => $vName, 'price' => $vPrice, 'sku' => $vin->str('sku', 40)];
        }
        if (count(array_unique(array_map(static fn (array $v): string => mb_strtolower($v['name']), $cleanVariants))) !== count($cleanVariants)) {
            $in->error('variants', 'Nama variasi tidak boleh sama.');
        }
        $in->done();

        if (!$confirmDuplicate) {
            $similar = $this->similarProducts((string) $name, $id);
            if ($similar !== []) {
                throw new ApiException(409, 'possible_duplicate', 'Produk dengan nama mirip sudah ada. Pastikan ini bukan produk yang sama.', ['similar' => $similar]);
            }
        }

        try {
            $id = $this->db->transaction(function () use ($id, $name, $categoryId, $description, $sku, $hasVariants, $price, $featured, $cleanVariants): int {
                if ($id === null) {
                    $id = $this->db->insert(
                        'INSERT INTO pos_products (category_id, name, description, sku, has_variants, price, is_featured) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$categoryId, $name, $description, $sku, $hasVariants ? 1 : 0, $hasVariants ? null : $price, $featured ? 1 : 0]
                    );
                    foreach ($cleanVariants as $i => $v) {
                        $this->db->insert('INSERT INTO pos_product_variants (product_id, name, price, sku, sort_order) VALUES (?, ?, ?, ?, ?)', [$id, $v['name'], $v['price'], $v['sku'], ($i + 1) * 10]);
                    }
                    $this->audit->record('product.created', 'product', $id, $name, ['has_variants' => $hasVariants, 'price' => $price, 'variants' => count($cleanVariants)]);

                    return $id;
                }
                $old = $this->db->one('SELECT * FROM pos_products WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Produk tidak ditemukan.');
                if ($hasVariants && (int) $this->db->scalar("SELECT COUNT(*) FROM pos_product_variants WHERE product_id = ? AND status = 'active'", [$id]) === 0) {
                    throw ApiException::validation(['has_variants' => 'Tambahkan minimal satu variasi aktif sebelum mengaktifkan "punya variasi".']);
                }
                $this->db->run(
                    'UPDATE pos_products SET category_id = ?, name = ?, description = ?, sku = ?, has_variants = ?, price = ?, is_featured = ? WHERE id = ?',
                    [$categoryId, $name, $description, $sku, $hasVariants ? 1 : 0, $hasVariants ? null : $price, $featured ? 1 : 0, $id]
                );
                $changes = [];
                foreach (['name' => $name, 'price' => $hasVariants ? null : $price, 'category_id' => $categoryId, 'has_variants' => $hasVariants ? 1 : 0] as $k => $v) {
                    if ((string) $old[$k] !== (string) $v && !($k === 'price' && $old[$k] !== null && $v !== null && Decimal::cmp((string) $old[$k], (string) $v) === 0)) {
                        $changes[$k] = ['from' => $old[$k], 'to' => $v];
                    }
                }
                $this->audit->record('product.updated', 'product', $id, $name, $changes);

                return $id;
            });
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['sku' => 'SKU sudah dipakai produk/variasi lain.']) : $e;
        }

        return $this->product($id);
    }

    /** A new row goes last; nobody types order numbers any more. Table and column names are constants. */
    private function nextSort(string $table, ?string $parentColumn = null, ?int $parentId = null): int
    {
        return 10 + (int) $this->db->scalar(
            "SELECT COALESCE(MAX(sort_order), 0) FROM $table" . ($parentColumn !== null ? " WHERE $parentColumn = ?" : ''),
            $parentColumn !== null ? [$parentId] : []
        );
    }

    /** @return list<array{id: int, name: string}> */
    private function similarProducts(string $name, ?int $excludeId): array
    {
        $norm = static fn (string $s): string => (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
        $target = $norm($name);
        $out = [];
        foreach ($this->db->all("SELECT id, name FROM pos_products WHERE status = 'active' AND id <> ?", [$excludeId ?? 0]) as $p) {
            $other = $norm((string) $p['name']);
            similar_text($target, $other, $pct);
            if ($other === $target || ($pct >= 88 && abs(strlen($other) - strlen($target)) <= 3)) {
                $out[] = ['id' => (int) $p['id'], 'name' => $p['name']];
            }
        }

        return $out;
    }

    public function setProductStatus(int $id, string $status): array
    {
        $this->actor->require('catalog.manage');
        $p = $this->find('pos_products', $id, 'Produk');
        $this->db->run('UPDATE pos_products SET status = ? WHERE id = ?', [$status, $id]);
        $this->audit->record('product.' . ($status === 'active' ? 'restored' : 'archived'), 'product', $id, (string) $p['name']);

        return ['id' => $id, 'status' => $status];
    }

    /** "Tersedia / Habis" toggle (manual), for the chosen outlet only. Cashiers may not change this; catalog managers can. */
    public function setAvailability(int $id, array $data): array
    {
        $this->actor->require('catalog.manage');
        $p = $this->find('pos_products', $id, 'Produk');
        $on = (new Input($data))->bool('is_available', true);
        $this->db->run(
            'INSERT INTO pos_product_outlets (product_id, outlet_id, is_available, updated_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_available = VALUES(is_available), updated_by = VALUES(updated_by)',
            [$id, Outlet::id(), $on ? 1 : 0, $this->actor->userId]
        );
        $this->audit->record('product.availability', 'product', $id, (string) $p['name'], ['is_available' => $on]);

        return ['id' => $id, 'is_available' => $on];
    }

    public function uploadProductPhoto(int $id, ?array $file): array
    {
        $this->actor->require('catalog.manage');
        $p = $this->find('pos_products', $id, 'Produk');
        if ($file === null) {
            throw ApiException::validation(['file' => 'Pilih foto produk.']);
        }
        $name = Upload::storeImage($file, $this->photoDir, 4 * 1048576, 800);
        $this->db->run('UPDATE pos_products SET photo = ? WHERE id = ?', [$name, $id]);
        if (Upload::isSafeName($p['photo'])) {
            @unlink($this->photoDir . '/' . $p['photo']);
        }
        $this->audit->record('product.photo', 'product', $id, (string) $p['name']);

        return ['photo' => $name];
    }

    /** Product-level exceptions to the category's add-on groups. */
    public function setOverrides(int $productId, array $data): array
    {
        $this->actor->require('catalog.manage');
        $p = $this->find('pos_products', $productId, 'Produk');
        $include = $this->validGroupIds((array) ($data['include'] ?? []));
        $exclude = array_values(array_diff($this->validGroupIds((array) ($data['exclude'] ?? [])), $include));
        $this->db->transaction(function () use ($productId, $include, $exclude): void {
            $this->db->run('DELETE FROM pos_product_addon_overrides WHERE product_id = ?', [$productId]);
            foreach ($include as $g) {
                $this->db->run("INSERT INTO pos_product_addon_overrides (product_id, group_id, mode) VALUES (?, ?, 'include')", [$productId, $g]);
            }
            foreach ($exclude as $g) {
                $this->db->run("INSERT INTO pos_product_addon_overrides (product_id, group_id, mode) VALUES (?, ?, 'exclude')", [$productId, $g]);
            }
        });
        $this->audit->record('product.addon_overrides', 'product', $productId, (string) $p['name'], ['include' => $include, 'exclude' => $exclude]);

        return ['preview' => (new Catalog($this->db))->groupPreview($productId)];
    }

    // ================================================================ variants

    public function saveVariant(array $data, ?int $productId = null, ?int $variantId = null): array
    {
        $this->actor->require('catalog.manage');
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama variasi');
        $price = $in->dec('price', 2, true, '0', false, '999999999', 'Harga');
        $sku = $in->str('sku', 40, false, 'SKU');
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        $in->done();
        try {
            if ($variantId === null) {
                $p = $this->find('pos_products', (int) $productId, 'Produk');
                $variantId = $this->db->insert(
                    'INSERT INTO pos_product_variants (product_id, name, price, sku, status, sort_order) VALUES (?, ?, ?, ?, ?, ?)',
                    [(int) $productId, $name, $price, $sku, $status, $this->nextSort('pos_product_variants', 'product_id', (int) $productId)]
                );
                $this->audit->record('variant.created', 'product', (int) $productId, $p['name'] . ' — ' . $name, ['price' => $price]);
            } else {
                $v = $this->find('pos_product_variants', $variantId, 'Variasi');
                if ($v['status'] === 'archived') {
                    throw ApiException::conflict('Variasi sudah diarsipkan.', 'archived');
                }
                $productId = (int) $v['product_id'];
                $this->db->run('UPDATE pos_product_variants SET name = ?, price = ?, sku = ?, status = ? WHERE id = ?', [$name, $price, $sku, $status, $variantId]);
                $this->audit->record('variant.updated', 'product', $productId, $v['name'] . ' → ' . $name, ['price' => ['from' => $v['price'], 'to' => $price], 'status' => $status]);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama variasi atau SKU sudah dipakai.']) : $e;
        }

        return $this->product((int) $productId);
    }

    public function archiveVariant(int $variantId): array
    {
        $this->actor->require('catalog.manage');
        $v = $this->find('pos_product_variants', $variantId, 'Variasi');
        $this->db->transaction(function () use ($v, $variantId): void {
            $this->db->run("UPDATE pos_product_variants SET status = 'archived', name = CONCAT(LEFT(name, 60), ' #arsip', id) WHERE id = ?", [$variantId]);
            // A product that has no active variants left can no longer be sold as "with variants".
            $left = (int) $this->db->scalar("SELECT COUNT(*) FROM pos_product_variants WHERE product_id = ? AND status = 'active'", [(int) $v['product_id']]);
            if ($left === 0) {
                foreach (Outlet::every() as $o) {
                    $this->db->run('INSERT INTO pos_product_outlets (product_id, outlet_id, is_available, updated_by) SELECT id, ?, 0, ? FROM pos_products WHERE id = ? AND has_variants = 1 ON DUPLICATE KEY UPDATE is_available = 0', [(int) $o['id'], $this->actor->userId, (int) $v['product_id']]);
                }
            }
        });
        $this->audit->record('variant.archived', 'product', (int) $v['product_id'], (string) $v['name']);

        return $this->product((int) $v['product_id']);
    }

    // ================================================================ add-on groups & items

    public function addonGroups(): array
    {
        $this->actor->require('catalog.manage');
        $groups = $this->db->all("SELECT * FROM pos_addon_groups ORDER BY status = 'archived', sort_order, name");
        $addons = [];
        foreach ($this->db->all("SELECT a.*, (SELECT COUNT(*) FROM pos_recipe_items r WHERE r.addon_id = a.id) AS recipe_count FROM pos_addons a WHERE a.status <> 'archived' ORDER BY a.sort_order, a.name") as $a) {
            $addons[(int) $a['group_id']][] = [
                'id' => (int) $a['id'],
                'name' => $a['name'],
                'price' => Decimal::trim((string) $a['price']),
                'max_qty' => (int) $a['max_qty'],
                'status' => $a['status'],
                'sort_order' => (int) $a['sort_order'],
                'photo' => $a['photo'],
                'has_bom' => (int) $a['recipe_count'] > 0,
            ];
        }
        $cats = [];
        foreach ($this->db->all('SELECT group_id, category_id FROM pos_category_addon_groups') as $r) {
            $cats[(int) $r['group_id']][] = (int) $r['category_id'];
        }
        $products = [];
        foreach ($this->db->all('SELECT o.group_id, o.mode, p.id, p.name FROM pos_product_addon_overrides o JOIN pos_products p ON p.id = o.product_id') as $r) {
            $products[(int) $r['group_id']][$r['mode']][] = ['id' => (int) $r['id'], 'name' => $r['name']];
        }

        return array_map(static fn (array $g): array => [
            'id' => (int) $g['id'],
            'name' => $g['name'],
            'selection' => $g['selection'],
            'is_required' => (bool) $g['is_required'],
            'min_select' => (int) $g['min_select'],
            'max_select' => (int) $g['max_select'],
            'status' => $g['status'],
            'sort_order' => (int) $g['sort_order'],
            'rule' => Catalog::ruleText($g),
            'addons' => $addons[(int) $g['id']] ?? [],
            'category_ids' => $cats[(int) $g['id']] ?? [],
            'included_products' => $products[(int) $g['id']]['include'] ?? [],
            'excluded_products' => $products[(int) $g['id']]['exclude'] ?? [],
        ], $groups);
    }

    public function saveGroup(array $data, ?int $id = null): array
    {
        $this->actor->require('catalog.manage');
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama grup');
        $selection = $in->enum('selection', ['single', 'multiple'], 'multiple', 'Jenis pilihan');
        $required = $in->bool('is_required');
        $min = $in->int('min_select', false, 0, 50, 'Minimum pilihan') ?? 0;
        $max = $in->int('max_select', false, 0, 50, 'Maksimum pilihan') ?? 0;
        if ($selection === 'single') {
            $max = 1;
            $min = $required ? 1 : 0;
        } else {
            if ($required && $min < 1) {
                $min = 1;
            }
            if ($max > 0 && $min > $max) {
                $in->error('min_select', 'Minimum tidak boleh lebih besar dari maksimum.');
            }
        }
        $in->done();
        try {
            if ($id === null) {
                $id = $this->db->insert(
                    'INSERT INTO pos_addon_groups (name, selection, is_required, min_select, max_select, sort_order) VALUES (?, ?, ?, ?, ?, ?)',
                    [$name, $selection, $required ? 1 : 0, $min, $max, $this->nextSort('pos_addon_groups')]
                );
                $this->audit->record('addon_group.created', 'addon_group', $id, $name);
            } else {
                $this->find('pos_addon_groups', $id, 'Grup add-on');
                $this->db->run(
                    'UPDATE pos_addon_groups SET name = ?, selection = ?, is_required = ?, min_select = ?, max_select = ? WHERE id = ?',
                    [$name, $selection, $required ? 1 : 0, $min, $max, $id]
                );
                $this->audit->record('addon_group.updated', 'addon_group', $id, $name, ['selection' => $selection, 'required' => $required, 'min' => $min, 'max' => $max]);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama grup sudah dipakai.']) : $e;
        }

        return ['id' => $id];
    }

    public function setGroupStatus(int $id, string $status): array
    {
        $this->actor->require('catalog.manage');
        $g = $this->find('pos_addon_groups', $id, 'Grup add-on');
        $this->db->run('UPDATE pos_addon_groups SET status = ? WHERE id = ?', [$status, $id]);
        $this->audit->record('addon_group.' . ($status === 'active' ? 'restored' : 'archived'), 'addon_group', $id, (string) $g['name']);

        return ['id' => $id, 'status' => $status];
    }

    /** Apply the group to whole categories (all their products get it by default). */
    public function setGroupCategories(int $groupId, array $data): array
    {
        $this->actor->require('catalog.manage');
        $g = $this->find('pos_addon_groups', $groupId, 'Grup add-on');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($data['category_ids'] ?? [])))));
        if ($ids !== []) {
            $found = array_map('intval', array_column($this->db->all('SELECT id FROM pos_categories WHERE id IN (' . implode(',', $ids) . ')'), 'id'));
            $ids = array_values(array_intersect($ids, $found));
        }
        $this->db->transaction(function () use ($groupId, $ids): void {
            $this->db->run('DELETE FROM pos_category_addon_groups WHERE group_id = ?', [$groupId]);
            foreach ($ids as $cid) {
                $this->db->run('INSERT INTO pos_category_addon_groups (category_id, group_id) VALUES (?, ?)', [$cid, $groupId]);
            }
        });
        $this->audit->record('addon_group.categories', 'addon_group', $groupId, (string) $g['name'], ['category_ids' => $ids]);

        return ['category_ids' => $ids];
    }

    public function saveAddon(array $data, ?int $groupId = null, ?int $addonId = null): array
    {
        $this->actor->require('catalog.manage');
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama add-on');
        $price = $in->dec('price', 2, true, '0', false, '999999999', 'Harga tambahan');
        $maxQty = $in->int('max_qty', false, 1, 20, 'Batas jumlah') ?? 1;
        $status = $in->enum('status', ['active', 'inactive'], 'active');
        $in->done();
        try {
            if ($addonId === null) {
                $g = $this->find('pos_addon_groups', (int) $groupId, 'Grup add-on');
                $addonId = $this->db->insert(
                    'INSERT INTO pos_addons (group_id, name, price, max_qty, status, sort_order) VALUES (?, ?, ?, ?, ?, ?)',
                    [(int) $groupId, $name, $price, $maxQty, $status, $this->nextSort('pos_addons', 'group_id', (int) $groupId)]
                );
                $this->audit->record('addon.created', 'addon', $addonId, $g['name'] . ' / ' . $name, ['price' => $price]);
            } else {
                $a = $this->find('pos_addons', $addonId, 'Add-on');
                $this->db->run('UPDATE pos_addons SET name = ?, price = ?, max_qty = ?, status = ? WHERE id = ?', [$name, $price, $maxQty, $status, $addonId]);
                $this->audit->record('addon.updated', 'addon', $addonId, (string) $name, ['price' => ['from' => $a['price'], 'to' => $price], 'status' => $status]);
            }
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama add-on sudah ada di grup ini.']) : $e;
        }

        return ['id' => $addonId];
    }

    public function archiveAddon(int $addonId): array
    {
        $this->actor->require('catalog.manage');
        $a = $this->find('pos_addons', $addonId, 'Add-on');
        $this->db->run("UPDATE pos_addons SET status = 'archived', name = CONCAT(LEFT(name, 60), ' #arsip', id) WHERE id = ?", [$addonId]);
        $this->audit->record('addon.archived', 'addon', $addonId, (string) $a['name']);

        return ['archived' => true];
    }

    // ================================================================ recipes (BOM)

    /** @param 'product'|'variant'|'addon' $ownerType */
    public function recipe(string $ownerType, int $ownerId): array
    {
        $this->actor->require('catalog.manage');
        $this->owner($ownerType, $ownerId);

        return ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'items' => (new Catalog($this->db))->recipes($ownerType, [$ownerId])[$ownerId] ?? []];
    }

    /**
     * Replaces the recipe of one product (without variants), variant or add-on.
     * Each line: inventory_item_id, qty, optional unit_id of the same kind (gram for a kg item).
     *
     * @param 'product'|'variant'|'addon' $ownerType
     */
    public function saveRecipe(string $ownerType, int $ownerId, array $data): array
    {
        $this->actor->require('bom.manage', 'Anda tidak memiliki izin mengubah BOM/resep.');
        $owner = $this->owner($ownerType, $ownerId);
        if ($ownerType === 'product' && (bool) $owner['has_variants']) {
            throw ApiException::validation(['items' => 'Produk ini punya variasi: atur BOM di masing-masing variasi.']);
        }
        $raw = (new Input($data))->list('items', false, 40, 'Bahan');
        $ids = array_values(array_unique(array_filter(array_map(static fn ($l) => is_array($l) ? (int) ($l['inventory_item_id'] ?? 0) : 0, $raw))));
        $items = [];
        if ($ids !== []) {
            foreach ($this->db->all(
                'SELECT i.id, i.name, i.status, i.base_unit_id, u.dimension, u.factor AS base_factor, u.code
                 FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id WHERE i.id IN (' . implode(',', $ids) . ')'
            ) as $r) {
                $items[(int) $r['id']] = $r;
            }
        }
        $units = [];
        foreach ($this->db->all("SELECT id, code, dimension, factor FROM inventory_units") as $u) {
            $units[(int) $u['id']] = $u;
        }

        $errors = [];
        $lines = [];
        foreach ($raw as $i => $l) {
            $in = new Input(is_array($l) ? $l : []);
            $itemId = $in->int('inventory_item_id', true, 1, PHP_INT_MAX, 'Bahan');
            $qty = $in->dec('qty', 4, true, '0', true, '9999999', 'Jumlah');
            $unitId = $in->int('unit_id', false, 1, 65535, 'Satuan');
            if (!$in->ok()) {
                $errors["items.$i.qty"] = 'Isi bahan dan jumlah (boleh desimal, mis. 0.25).';
                continue;
            }
            $item = $items[$itemId] ?? null;
            if ($item === null) {
                $errors["items.$i.inventory_item_id"] = 'Bahan tidak ditemukan di Inventory.';
                continue;
            }
            if (isset($lines[$itemId])) {
                $errors["items.$i.inventory_item_id"] = $item['name'] . ' sudah ada di resep ini.';
                continue;
            }
            $qtyBase = $qty;
            if ($unitId !== null && $unitId !== (int) $item['base_unit_id']) {
                $unit = $units[$unitId] ?? null;
                if ($unit === null || $unit['dimension'] !== $item['dimension']) {
                    $errors["items.$i.unit_id"] = 'Satuan tidak sejenis dengan satuan dasar ' . $item['name'] . ' (' . $item['code'] . ').';
                    continue;
                }
                $qtyBase = Decimal::div(Decimal::mul((string) $qty, (string) $unit['factor'], 8), (string) $item['base_factor'], 4);
            }
            if (!Decimal::isPositive($qtyBase)) {
                $errors["items.$i.qty"] = 'Jumlah terlalu kecil (minimal 0.0001 ' . $item['code'] . ').';
                continue;
            }
            $lines[$itemId] = ['qty' => $qtyBase, 'unit_id' => $unitId, 'input_qty' => $unitId !== null ? $qty : null, 'name' => $item['name'], 'code' => $item['code']];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        $column = ['product' => 'product_id', 'variant' => 'variant_id', 'addon' => 'addon_id'][$ownerType];
        $before = (new Catalog($this->db))->recipes($ownerType, [$ownerId])[$ownerId] ?? [];
        $this->db->transaction(function () use ($column, $ownerId, $lines): void {
            $this->db->run("DELETE FROM pos_recipe_items WHERE $column = ?", [$ownerId]);
            foreach ($lines as $itemId => $l) {
                $this->db->run(
                    "INSERT INTO pos_recipe_items ($column, inventory_item_id, qty, input_unit_id, input_qty) VALUES (?, ?, ?, ?, ?)",
                    [$ownerId, $itemId, $l['qty'], $l['unit_id'], $l['input_qty']]
                );
            }
        });
        $this->audit->record('bom.updated', $ownerType, $ownerId, (string) ($owner['label'] ?? $owner['name']), [
            'before' => array_map(static fn (array $r): string => $r['name'] . ' ' . Decimal::trim($r['qty']) . ' ' . $r['unit'], $before),
            'after' => array_values(array_map(static fn (array $l): string => $l['name'] . ' ' . Decimal::trim($l['qty']) . ' ' . $l['code'], $lines)),
        ]);

        return $this->recipe($ownerType, $ownerId);
    }

    /** All sellable things and whether they have a BOM — the "BOM / Resep" overview. */
    public function bomOverview(): array
    {
        $this->actor->require('catalog.manage');
        $catalog = new Catalog($this->db);
        $products = $this->db->all("SELECT p.id, p.name, p.has_variants, c.name AS category_name FROM pos_products p LEFT JOIN pos_categories c ON c.id = p.category_id WHERE p.status = 'active' ORDER BY c.sort_order, p.name");
        $variants = $this->db->all("SELECT v.id, v.product_id, v.name FROM pos_product_variants v WHERE v.status = 'active' ORDER BY v.sort_order, v.price");
        $addons = $this->db->all("SELECT a.id, a.name, g.name AS group_name FROM pos_addons a JOIN pos_addon_groups g ON g.id = a.group_id WHERE a.status = 'active' AND g.status = 'active' ORDER BY g.sort_order, a.sort_order, a.name");
        $pr = $catalog->recipes('product', array_map(static fn (array $r): int => (int) $r['id'], $products));
        $vr = $catalog->recipes('variant', array_map(static fn (array $r): int => (int) $r['id'], $variants));
        $ar = $catalog->recipes('addon', array_map(static fn (array $r): int => (int) $r['id'], $addons));
        $byProduct = [];
        foreach ($variants as $v) {
            $byProduct[(int) $v['product_id']][] = ['owner_type' => 'variant', 'id' => (int) $v['id'], 'name' => $v['name'], 'recipe' => $vr[(int) $v['id']] ?? []];
        }

        return [
            'products' => array_map(static fn (array $p): array => [
                'id' => (int) $p['id'],
                'name' => $p['name'],
                'category_name' => $p['category_name'],
                'has_variants' => (bool) $p['has_variants'],
                'recipe' => (bool) $p['has_variants'] ? null : ($pr[(int) $p['id']] ?? []),
                'variants' => (bool) $p['has_variants'] ? ($byProduct[(int) $p['id']] ?? []) : [],
            ], $products),
            'addons' => array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'name' => $a['name'], 'group_name' => $a['group_name'], 'recipe' => $ar[(int) $a['id']] ?? []], $addons),
        ];
    }

    /** Raw materials from Inventory (the single master) for the BOM picker. */
    public function inventoryItems(): array
    {
        $this->actor->require('catalog.manage');
        $units = [];
        foreach ($this->db->all("SELECT id, code, name, dimension, factor FROM inventory_units WHERE status = 'active' ORDER BY factor") as $u) {
            $units[$u['dimension']][] = ['id' => (int) $u['id'], 'code' => $u['code'], 'factor' => Decimal::trim((string) $u['factor'])];
        }

        return array_map(static fn (array $i): array => [
            'id' => (int) $i['id'],
            'name' => $i['name'],
            'unit' => $i['code'],
            'base_unit_id' => (int) $i['base_unit_id'],
            'units' => $units[$i['dimension']] ?? [],
            'on_hand' => Decimal::trim((string) $i['on_hand']),
        ], $this->db->all(
            "SELECT i.id, i.name, i.base_unit_id, u.code, u.dimension, COALESCE(b.on_hand, 0) AS on_hand
             FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id LEFT JOIN " . Outlet::stock() . " b ON b.item_id = i.id
             WHERE i.status = 'active' ORDER BY i.name"
        ));
    }

    // ================================================================ helpers

    /** @return list<int> */
    private function validGroupIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $found = array_map('intval', array_column($this->db->all('SELECT id FROM pos_addon_groups WHERE id IN (' . implode(',', $ids) . ')'), 'id'));

        return array_values(array_intersect($ids, $found));
    }

    /** @return array<string, mixed> */
    private function owner(string $type, int $id): array
    {
        return match ($type) {
            'product' => $this->find('pos_products', $id, 'Produk'),
            'variant' => ($v = $this->db->one('SELECT v.*, CONCAT(p.name, \' — \', v.name) AS label FROM pos_product_variants v JOIN pos_products p ON p.id = v.product_id WHERE v.id = ?', [$id])) ?? throw ApiException::notFound('Variasi tidak ditemukan.'),
            'addon' => $this->find('pos_addons', $id, 'Add-on'),
            default => throw ApiException::notFound('Jenis resep tidak dikenal.'),
        };
    }

    /** @return array<string, mixed> */
    private function find(string $table, int $id, string $label): array
    {
        return $this->db->one("SELECT * FROM {$table} WHERE id = ?", [$id]) ?? throw ApiException::notFound($label . ' tidak ditemukan.');
    }
}
