<?php

/**
 * One-time migration of the OLD Van Damik POS + Inventory data into Van Damik OS.
 *
 * The old databases are only READ. Everything is written in ONE database transaction on the new
 * database and rolled back unless every reconciliation check passes. Refuses to run twice.
 *
 * Rules (decided from the old data, see docs in Portal Login/docs/MIGRASI-CPANEL.md):
 *  - Stock quantity = old POS branch stock. It equals the old Inventory balance for every item
 *    except Roti Tawar, where old Inventory counted the same opening stock twice (+10).
 *  - A negative old stock cannot exist in the new ledger: it opens at 0 and is reported.
 *  - Materials that are really menu items or leftover duplicates are not stock items: skipped.
 *  - Old sales, shifts and users stay archived in the old databases.
 *  - A menu item priced Rp 0 is imported as unavailable until the owner sets a price.
 *
 * CLI:  php cli/migrate-old-data.php "mysql:host=..;dbname=old_pos" user pass "mysql:host=..;dbname=old_inv" user pass [--apply]
 * Web:  define VDOS_MIGRATE_LIB, require this file, call vdosMigrate().
 */

declare(strict_types=1);

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Env;
use VanDamik\Inventory\Domain\StockService;

require_once dirname(__DIR__) . '/src/bootstrap.php';

const VDOS_MIGRATION_BRANCH = 1;

final class VdosMigrationRollback extends RuntimeException
{
}

function vdosTargetDb(): Db
{
    return new Db([
        'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
        'port' => Env::int('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', '') ?? '',
        'username' => Env::get('DB_USERNAME', '') ?? '',
        'password' => Env::get('DB_PASSWORD', '') ?? '',
        'ssl' => Env::bool('DB_SSL'),
        'ssl_ca' => Env::get('DB_SSL_CA'),
    ]);
}

/** @return array<string, mixed> Report. Nothing is kept unless $apply is true and every check passed. */
function vdosMigrate(PDO $pos, PDO $inv, Db $db, bool $apply): array
{
    $report = ['applied' => false, 'decisions' => [], 'skipped' => [], 'items' => [], 'checks' => []];
    $fetch = static fn (PDO $pdo, string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $byId = static function (array $rows, string $key = 'id'): array {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r[$key]] = $r;
        }

        return $out;
    };

    // ---- read the old data (read-only)
    $products = $byId($fetch($pos, 'SELECT * FROM products ORDER BY id'));
    $categories = $fetch($pos, 'SELECT * FROM categories ORDER BY id');
    $variantRows = $fetch($pos, 'SELECT * FROM product_variants ORDER BY product_id, sort_order, id');
    $bom = $fetch($pos, 'SELECT * FROM product_bom_items ORDER BY id');
    $addons = $fetch($pos, 'SELECT * FROM product_addons ORDER BY sort_order, id');
    $links = $fetch($pos, 'SELECT * FROM product_addon_links ORDER BY id');
    $stocks = $byId($fetch($pos, 'SELECT * FROM product_stocks WHERE branch_id = ' . VDOS_MIGRATION_BRANCH), 'product_id');
    $settings = [];
    foreach ($fetch($pos, 'SELECT `key`, value FROM settings') as $s) {
        $settings[$s['key']] = $s['value'];
    }
    $materials = $byId($fetch($inv, 'SELECT m.*, u.symbol FROM materials m JOIN units u ON u.id = m.base_unit_id ORDER BY m.id'));
    $balances = $byId($fetch($inv, 'SELECT material_id, quantity, avg_cost FROM inventory_balances WHERE variant_key = 0 OR variant_key IS NULL'), 'material_id');
    $suppliers = $fetch($inv, 'SELECT * FROM suppliers ORDER BY id');

    $work = static function () use ($db, $products, $categories, $variantRows, $bom, $addons, $links, $stocks, $settings, $materials, $balances, $suppliers, &$report, $apply): void {
        if ((int) $db->scalar('SELECT COUNT(*) FROM inventory_items') + (int) $db->scalar('SELECT COUNT(*) FROM pos_products') > 0) {
            throw new RuntimeException('Database baru sudah berisi data; migrasi tidak dijalankan dua kali.');
        }

        // ---- units that exist in the old data but not in the new defaults
        $units = [];
        foreach ($db->all('SELECT id, code FROM inventory_units') as $u) {
            $units[$u['code']] = (int) $u['id'];
        }
        foreach (['sachet' => 'sachet', 'botol' => 'botol', 'porsi' => 'porsi'] as $code => $name) {
            if (!isset($units[$code])) {
                $units[$code] = $db->insert("INSERT INTO inventory_units (code, name, dimension, factor, is_system) VALUES (?, ?, 'count', 1, 0)", [$code, $name]);
            }
        }

        // ---- suppliers
        foreach ($suppliers as $s) {
            $db->run(
                'INSERT INTO inventory_suppliers (name, phone, address, notes, status) VALUES (?, ?, ?, ?, ?)',
                [$s['supplier_name'], ($s['whatsapp'] ?: $s['phone']) ?: null, $s['address'] ?: null, $s['notes'] ?: null, $s['status'] === 'active' ? 'active' : 'inactive']
            );
        }

        // ---- which old records are real stock items
        $hasBom = static fn (array $p): bool => (int) $p['has_bom'] === 1;
        $itemDefs = [];  // old product id => definition
        foreach ($materials as $m) {
            $pid = (int) $m['pos_product_id'];
            $p = $products[$pid] ?? null;
            if ($p === null) {
                $report['skipped'][] = "Material #{$m['id']} {$m['name']}: produk POS-nya sudah dihapus, saldo 0 (duplikat).";
                continue;
            }
            if ($hasBom($p)) {
                $report['skipped'][] = "Material #{$m['id']} {$m['name']}: sebenarnya menu jadi (punya resep), bukan bahan.";
                continue;
            }
            $itemDefs[$pid] = ['name' => $m['name'], 'sku' => $m['sku'], 'unit' => $m['symbol'], 'material' => (int) $m['id']];
        }
        $usedAsIngredient = array_flip(array_map(static fn ($b) => (int) $b['ingredient_id'], $bom));
        foreach ($products as $pid => $p) {
            if (!isset($itemDefs[$pid]) && !$hasBom($p) && ((int) $p['is_sellable'] === 1 || isset($usedAsIngredient[$pid]))) {
                $itemDefs[$pid] = ['name' => $p['name'], 'sku' => $p['sku'], 'unit' => $p['unit'], 'material' => null];
            }
        }
        ksort($itemDefs);

        // ---- items and opening stock through the real ledger path
        $actor = new Actor(0, 'Migrasi sistem lama', '', 'owner', 'Sistem', ['stock.adjust']);
        $audit = new Audit($db, 'inventory_audit_logs', $actor, '', 'migrasi');
        $stockService = new StockService($db, $actor, $audit);
        $itemOf = [];    // old product id => new item id
        $expected = [];  // new item id => expected on hand
        foreach ($itemDefs as $pid => $def) {
            $p = $products[$pid];
            $unitId = $units[$def['unit']] ?? throw new RuntimeException("Satuan tidak dikenal: {$def['unit']} ({$def['name']})");
            $posQty = (string) ($stocks[$pid]['stock'] ?? '0');
            $invQty = $def['material'] !== null ? (string) ($balances[$def['material']]['quantity'] ?? '0') : null;
            $qty = $posQty;
            $note = 'Dipindahkan dari sistem lama (produk POS #' . $pid . ($def['material'] !== null ? ', material #' . $def['material'] : '') . ').';
            $cost = (string) ($def['material'] !== null ? ($balances[$def['material']]['avg_cost'] ?? '0') : '0');
            if (Decimal::isZero($cost)) {
                $cost = (string) $p['cost_price'];
            }
            if (Decimal::isPositive($cost)) {
                $note .= ' HPP lama Rp ' . Decimal::trim($cost) . '.';
            }
            $reason = 'Saldo akhir sistem lama, migrasi 2026-11-05';
            if ($invQty !== null && Decimal::cmp($invQty, $qty) !== 0) {
                $reason .= '. Inventory lama ' . Decimal::trim($invQty) . ' memuat stok awal ganda, dipakai POS ' . Decimal::trim($qty);
                $report['decisions'][] = "{$def['name']}: Inventory lama " . Decimal::trim($invQty) . ', POS lama ' . Decimal::trim($qty) . ' → dipakai ' . Decimal::trim(Decimal::max($qty, '0')) . '.';
            }
            if (Decimal::isNegative($qty)) {
                $report['decisions'][] = "{$def['name']}: saldo lama " . Decimal::trim($qty) . ' (minus) → dibuka 0.';
                $note .= ' Saldo lama ' . Decimal::trim($qty) . ' (minus), dibuka 0.';
                $qty = '0';
            }
            $id = $db->insert(
                "INSERT INTO inventory_items (sku, name, base_unit_id, min_stock, status, notes, created_by) VALUES (?, ?, ?, ?, 'active', ?, 0)",
                [$def['sku'], $def['name'], $unitId, (string) ($stocks[$pid]['min_stock'] ?? '0'), mb_substr($note, 0, 500)]
            );
            $db->run('INSERT INTO inventory_stock_balances (item_id, on_hand) VALUES (?, 0)', [$id]);
            $audit->record('item.created', 'item', $id, $def['name'], ['migrated_from_product' => $pid]);
            if (Decimal::isPositive($qty)) {
                $stockService->postAdjustment($id, Decimal::round($qty, 4), 'opening', mb_substr($reason, 0, 200), 'opening-item-' . $id);
            }
            $itemOf[$pid] = $id;
            $expected[$id] = Decimal::round($qty, 4);
            $report['items'][] = ['name' => $def['name'], 'unit' => $def['unit'], 'pos_lama' => Decimal::trim($posQty), 'inventory_lama' => $invQty === null ? null : Decimal::trim($invQty), 'saldo_awal' => Decimal::trim($qty)];
        }

        // ---- POS menu
        $sellable = array_filter($products, static fn ($p) => (int) $p['is_sellable'] === 1);
        $usedCategories = array_flip(array_map(static fn ($p) => (int) $p['category_id'], $sellable));
        $categoryOf = [];
        $order = 0;
        foreach ($categories as $c) {
            if (!isset($usedCategories[(int) $c['id']])) {
                $report['skipped'][] = "Kategori {$c['name']}: tidak punya menu (isinya bahan, kini di Inventory).";
                continue;
            }
            $order += 10;
            $categoryOf[(int) $c['id']] = $db->insert('INSERT INTO pos_categories (name, sort_order) VALUES (?, ?)', [$c['name'], $order]);
        }
        $variantsOf = [];
        foreach ($variantRows as $v) {
            $variantsOf[(int) $v['product_id']][] = $v;
        }
        $productOf = [];
        $variantOf = [];
        $order = 0;
        foreach ($sellable as $pid => $p) {
            $order += 10;
            $vars = $variantsOf[$pid] ?? [];
            $useVariants = $vars !== [] && (int) $p['has_variants'] === 1;
            $price = $useVariants ? null : (string) $p['selling_price'];
            $free = $useVariants
                ? array_filter($vars, static fn ($v) => (int) $v['is_active'] === 1 && Decimal::isPositive((string) $v['price'])) === []
                : !Decimal::isPositive((string) $price);
            if ($free) {
                $report['decisions'][] = "{$p['name']}: harga lama Rp 0 → disimpan sebagai Habis sampai harga diisi.";
            }
            $newId = $db->insert(
                'INSERT INTO pos_products (category_id, name, sku, has_variants, price, is_available, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$categoryOf[(int) $p['category_id']] ?? null, $p['name'], $p['sku'], $useVariants ? 1 : 0, $price, $free ? 0 : 1, $order]
            );
            $productOf[$pid] = $newId;
            if ($useVariants) {
                $vOrder = 0;
                foreach ($vars as $v) {
                    $vOrder += 10;
                    $variantOf[$pid][$v['name']] = $db->insert(
                        'INSERT INTO pos_product_variants (product_id, name, price, status, sort_order) VALUES (?, ?, ?, ?, ?)',
                        [$newId, $v['name'], (string) $v['price'], (int) $v['is_active'] === 1 ? 'active' : 'inactive', $vOrder]
                    );
                }
            }
        }

        // ---- add-ons: the old flat list becomes one "Topping" group, offered on the linked products
        $groupId = $db->insert("INSERT INTO pos_addon_groups (name, selection, is_required, min_select, max_select, sort_order) VALUES ('Topping', 'multiple', 0, 0, 0, 10)");
        $addonOf = [];
        $order = 0;
        foreach ($addons as $a) {
            $order += 10;
            $addonOf[(int) $a['id']] = $db->insert(
                'INSERT INTO pos_addons (group_id, name, price, status, sort_order) VALUES (?, ?, ?, ?, ?)',
                [$groupId, $a['name'], (string) $a['price'], (int) $a['is_active'] === 1 ? 'active' : 'inactive', $order]
            );
        }
        $linked = array_unique(array_map(static fn ($l) => (int) $l['product_id'], $links));
        foreach ($linked as $pid) {
            if (isset($productOf[$pid])) {
                $db->run("INSERT INTO pos_product_addon_overrides (product_id, group_id, mode) VALUES (?, ?, 'include')", [$productOf[$pid], $groupId]);
            }
        }

        // ---- recipes
        $addRecipe = static function (?int $product, ?int $variant, ?int $addon, int $item, string $qty) use ($db): void {
            $unit = (int) $db->scalar('SELECT base_unit_id FROM inventory_items WHERE id = ?', [$item]);
            $db->run(
                'INSERT INTO pos_recipe_items (product_id, variant_id, addon_id, inventory_item_id, qty, input_unit_id, input_qty) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$product, $variant, $addon, $item, $qty, $unit, $qty]
            );
        };
        $recipeExpected = 0;
        foreach ($sellable as $pid => $p) {  // menu item sold as-is: uses exactly one of its own stock item
            if (!$hasBom($p) && isset($itemOf[$pid])) {
                $addRecipe($productOf[$pid], null, null, $itemOf[$pid], '1');
                $recipeExpected++;
            }
        }
        foreach ($bom as $b) {
            $pid = (int) $b['product_id'];
            if (!isset($productOf[$pid])) {
                throw new RuntimeException("Resep #{$b['id']}: produk #$pid bukan menu.");
            }
            $item = $itemOf[(int) $b['ingredient_id']] ?? throw new RuntimeException("Resep #{$b['id']}: bahan #{$b['ingredient_id']} tidak ditemukan.");
            if ($b['variant_name'] === null) {
                $addRecipe($productOf[$pid], null, null, $item, (string) $b['quantity']);
            } else {
                $variant = $variantOf[$pid][$b['variant_name']] ?? throw new RuntimeException("Resep #{$b['id']}: variasi {$b['variant_name']} tidak ditemukan.");
                $addRecipe(null, $variant, null, $item, (string) $b['quantity']);
            }
            $recipeExpected++;
        }
        foreach ($addons as $a) {
            if ($a['ingredient_id'] !== null && Decimal::isPositive((string) $a['ingredient_qty'])) {
                $addRecipe(null, null, $addonOf[(int) $a['id']], $itemOf[(int) $a['ingredient_id']], (string) $a['ingredient_qty']);
                $recipeExpected++;
            }
        }

        // ---- store settings (JSON values)
        $set = static fn (string $key, mixed $value) => $db->run('UPDATE pos_settings SET setting_value = ? WHERE setting_key = ?', [json_encode($value, JSON_UNESCAPED_UNICODE), $key]);
        $set('store_name', (string) ($settings['store_name'] ?? 'Van Damik'));
        $set('store_address', (string) ($settings['store_address'] ?? ''));
        $set('store_phone', (string) ($settings['store_phone'] ?? ''));
        $set('receipt_footer', (string) ($settings['receipt_footer'] ?? 'Terima kasih!'));
        $set('paper_width', (int) ($settings['receipt_width'] ?? 58));
        $set('auto_print', (string) ($settings['auto_print_receipt_enabled'] ?? '0') === '1');

        (new Audit($db, 'pos_audit_logs', $actor, '', 'migrasi'))->record('migration.imported', 'migration', '2026-11-05', 'Menu dari POS lama', ['products' => count($productOf)]);

        // ---- reconciliation: every check reads back from the NEW tables
        $check = static function (string $label, mixed $want, mixed $got) use (&$report): void {
            $report['checks'][] = ['label' => $label, 'expected' => (string) $want, 'actual' => (string) $got, 'pass' => (string) $want === (string) $got];
        };
        $count = static fn (string $t): int => (int) $db->scalar("SELECT COUNT(*) FROM $t");
        $check('Supplier', count($suppliers), $count('inventory_suppliers'));
        $check('Bahan (item stok)', count($itemDefs), $count('inventory_items'));
        $check('Kategori menu', count($categoryOf), $count('pos_categories'));
        $check('Produk menu', count($sellable), $count('pos_products'));
        $check('Variasi', count($variantRows), $count('pos_product_variants'));
        $check('Add-on', count($addons), $count('pos_addons'));
        $check('Baris resep', $recipeExpected, $count('pos_recipe_items'));
        $check('Ledger tanpa saldo minus', 0, (int) $db->scalar('SELECT COUNT(*) FROM inventory_stock_movements WHERE balance_after < 0'));

        $bad = [];
        foreach ($expected as $id => $qty) {
            $bal = (string) $db->scalar('SELECT on_hand FROM inventory_stock_balances WHERE item_id = ?', [$id]);
            $sum = (string) ($db->scalar('SELECT COALESCE(SUM(qty_change), 0) FROM inventory_stock_movements WHERE item_id = ?', [$id]));
            if (Decimal::cmp($bal, $qty) !== 0 || Decimal::cmp($sum, $qty) !== 0) {
                $bad[] = "item $id: harapan $qty, saldo $bal, ledger $sum";
            }
        }
        $check('Saldo = harapan = jumlah ledger (per bahan)', 0, count($bad));
        $report['stock_mismatch'] = $bad;

        $priceBad = 0;
        foreach ($sellable as $pid => $p) {
            if (isset($variantOf[$pid])) {
                foreach ($variantsOf[$pid] as $v) {
                    $got = (string) $db->scalar('SELECT price FROM pos_product_variants WHERE id = ?', [$variantOf[$pid][$v['name']]]);
                    $priceBad += Decimal::cmp($got, (string) $v['price']) !== 0 ? 1 : 0;
                }
            } else {
                $got = (string) $db->scalar('SELECT price FROM pos_products WHERE id = ?', [$productOf[$pid]]);
                $priceBad += Decimal::cmp($got, (string) $p['selling_price']) !== 0 ? 1 : 0;
            }
        }
        $check('Harga menu sama dengan sistem lama', 0, $priceBad);

        $recipeBad = 0;
        foreach ($bom as $b) {
            $pid = (int) $b['product_id'];
            $where = $b['variant_name'] === null ? ['product_id', $productOf[$pid]] : ['variant_id', $variantOf[$pid][$b['variant_name']]];
            $got = $db->scalar("SELECT qty FROM pos_recipe_items WHERE {$where[0]} = ? AND inventory_item_id = ?", [$where[1], $itemOf[(int) $b['ingredient_id']]]);
            $recipeBad += $got === null || Decimal::cmp((string) $got, (string) $b['quantity']) !== 0 ? 1 : 0;
        }
        $check('Resep sama dengan BOM lama', 0, $recipeBad);

        $noRecipe = (int) $db->scalar(
            "SELECT COUNT(*) FROM pos_products p
             WHERE NOT EXISTS (SELECT 1 FROM pos_recipe_items r WHERE r.product_id = p.id)
               AND NOT EXISTS (SELECT 1 FROM pos_recipe_items r JOIN pos_product_variants v ON v.id = r.variant_id WHERE v.product_id = p.id)"
        );
        $check('Produk menu tanpa resep', 0, $noRecipe);

        foreach ($report['checks'] as $c) {
            if (!$c['pass']) {
                throw new RuntimeException('Rekonsiliasi gagal: ' . $c['label'] . ' (harapan ' . $c['expected'] . ', hasil ' . $c['actual'] . ')');
            }
        }
        if (!$apply) {
            throw new VdosMigrationRollback('dry-run');
        }
        $report['applied'] = true;
    };

    try {
        $db->transaction($work);
    } catch (VdosMigrationRollback) {
        // dry run: rolled back on purpose, report stands
    }

    return $report;
}

if (!defined('VDOS_MIGRATE_LIB') && PHP_SAPI === 'cli') {
    if ($argc < 7) {
        fwrite(STDERR, "Pakai: php cli/migrate-old-data.php <dsnPos> <user> <pass> <dsnInv> <user> <pass> [--apply]\n");
        exit(1);
    }
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    $report = vdosMigrate(new PDO($argv[1], $argv[2], $argv[3], $opts), new PDO($argv[4], $argv[5], $argv[6], $opts), vdosTargetDb(), in_array('--apply', $argv, true));
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
