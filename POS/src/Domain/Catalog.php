<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Outlet;

/**
 * Read model of the menu: products, variants, add-on groups that apply to each
 * product, recipes (BOM) and how many portions the shared stock allows.
 *
 * Add-on group resolution for a product:
 *   1. groups assigned to the product's category (default)
 *   2. minus groups the product excludes
 *   3. plus groups added only to this product
 *   4. each group at most once; archived groups never apply
 */
final class Catalog
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<int>> product_id => ordered group ids
     */
    public function effectiveGroupIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $productIds));
        $out = array_fill_keys(array_map('intval', $productIds), []);

        $rows = $this->db->all(
            "SELECT p.id AS product_id, g.id AS group_id, g.sort_order, 'category' AS origin
             FROM pos_products p
             JOIN pos_category_addon_groups cg ON cg.category_id = p.category_id
             JOIN pos_addon_groups g ON g.id = cg.group_id AND g.status = 'active'
             WHERE p.id IN ($in)
             UNION ALL
             SELECT o.product_id, g.id, g.sort_order, o.mode
             FROM pos_product_addon_overrides o
             JOIN pos_addon_groups g ON g.id = o.group_id AND g.status = 'active'
             WHERE o.product_id IN ($in)"
        );
        $sets = [];
        foreach ($rows as $r) {
            $pid = (int) $r['product_id'];
            $gid = (int) $r['group_id'];
            $sets[$pid][$gid] ??= ['sort' => (int) $r['sort_order'], 'category' => false, 'include' => false, 'exclude' => false];
            $sets[$pid][$gid][$r['origin']] = true;
        }
        foreach ($sets as $pid => $groups) {
            $applied = array_filter($groups, static fn (array $g): bool => ($g['category'] && !$g['exclude']) || $g['include']);
            uasort($applied, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $out[$pid] = array_map('intval', array_keys($applied));
        }

        return $out;
    }

    /**
     * Explains, for the Backoffice preview, which groups apply and why.
     *
     * @return list<array<string, mixed>>
     */
    public function groupPreview(int $productId): array
    {
        $product = $this->db->one('SELECT id, category_id FROM pos_products WHERE id = ?', [$productId]);
        if ($product === null) {
            return [];
        }
        $fromCategory = array_map('intval', array_column($this->db->all(
            'SELECT group_id FROM pos_category_addon_groups WHERE category_id = ?',
            [(int) ($product['category_id'] ?? 0)]
        ), 'group_id'));
        $overrides = [];
        foreach ($this->db->all('SELECT group_id, mode FROM pos_product_addon_overrides WHERE product_id = ?', [$productId]) as $o) {
            $overrides[(int) $o['group_id']] = $o['mode'];
        }
        $effective = $this->effectiveGroupIds([$productId])[$productId] ?? [];
        $groups = $this->groups(array_values(array_unique([...$fromCategory, ...array_keys($overrides)])), false);

        $out = [];
        foreach ($groups as $gid => $g) {
            $origin = in_array($gid, $fromCategory, true) ? 'category' : 'product';
            $mode = $overrides[$gid] ?? null;
            $out[] = [
                'group_id' => $gid,
                'name' => $g['name'],
                'status' => $g['status'],
                'origin' => $origin,
                'override' => $mode,
                'applies' => in_array($gid, $effective, true),
                'rule' => self::ruleText($g),
                'addons' => array_map(static fn (array $a): string => $a['name'], $g['addons']),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [!$a['applies'], $a['name']] <=> [!$b['applies'], $b['name']]);

        return $out;
    }

    /**
     * @param list<int> $groupIds
     * @return array<int, array<string, mixed>> group id => group with active addons
     */
    public function groups(array $groupIds, bool $activeOnly = true): array
    {
        if ($groupIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $groupIds));
        $groups = [];
        foreach ($this->db->all("SELECT * FROM pos_addon_groups WHERE id IN ($in)" . ($activeOnly ? " AND status = 'active'" : '') . ' ORDER BY sort_order, name') as $g) {
            $groups[(int) $g['id']] = [
                'id' => (int) $g['id'],
                'name' => $g['name'],
                'selection' => $g['selection'],
                'is_required' => (bool) $g['is_required'],
                'min_select' => (int) $g['min_select'],
                'max_select' => (int) $g['max_select'],
                'status' => $g['status'],
                'addons' => [],
            ];
        }
        if ($groups === []) {
            return [];
        }
        $in = implode(',', array_keys($groups));
        foreach ($this->db->all("SELECT * FROM pos_addons WHERE group_id IN ($in) AND status = 'active' ORDER BY sort_order, name") as $a) {
            $groups[(int) $a['group_id']]['addons'][] = [
                'id' => (int) $a['id'],
                'group_id' => (int) $a['group_id'],
                'name' => $a['name'],
                'price' => Decimal::trim((string) $a['price']),
                'max_qty' => (int) $a['max_qty'],
                'photo' => $a['photo'],
            ];
        }

        return $groups;
    }

    /** "Wajib pilih 1", "Opsional, maks. 3", ... */
    public static function ruleText(array $g): string
    {
        $min = max((int) $g['min_select'], $g['is_required'] ? 1 : 0);
        $max = $g['selection'] === 'single' ? 1 : (int) $g['max_select'];
        if ($g['selection'] === 'single') {
            return $min >= 1 ? 'Wajib pilih 1' : 'Opsional, pilih 1';
        }
        $parts = [$min >= 1 ? 'Wajib, min. ' . $min : 'Opsional'];
        if ($max > 0) {
            $parts[] = 'maks. ' . $max;
        }

        return implode(', ', $parts);
    }

    /**
     * Recipes for many owners at once.
     *
     * @param 'product'|'variant'|'addon' $ownerType
     * @param list<int> $ownerIds
     * @return array<int, list<array{inventory_item_id: int, qty: string, name: string, unit: string, item_status: string}>>
     */
    public function recipes(string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }
        $column = ['product' => 'product_id', 'variant' => 'variant_id', 'addon' => 'addon_id'][$ownerType];
        $in = implode(',', array_map('intval', $ownerIds));
        $out = [];
        foreach ($this->db->all(
            "SELECT r.$column AS owner_id, r.inventory_item_id, r.qty, r.input_unit_id, r.input_qty, i.name, i.status AS item_status, u.code AS unit, iu.code AS input_unit
             FROM pos_recipe_items r
             JOIN inventory_items i ON i.id = r.inventory_item_id
             JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_units iu ON iu.id = r.input_unit_id
             WHERE r.$column IN ($in) ORDER BY i.name"
        ) as $r) {
            $out[(int) $r['owner_id']][] = [
                'inventory_item_id' => (int) $r['inventory_item_id'],
                'qty' => Decimal::round((string) $r['qty'], 4),
                'name' => (string) $r['name'],
                'unit' => (string) $r['unit'],
                'item_status' => (string) $r['item_status'],
                'input_unit' => $r['input_unit'],
                'input_qty' => $r['input_qty'] !== null ? Decimal::trim((string) $r['input_qty']) : null,
            ];
        }

        return $out;
    }

    /**
     * Available stock per raw material = on hand − active QRIS reservations (not locked; for display only).
     *
     * @param list<int>|null $itemIds null = all
     * @return array<int, string>
     */
    public function availableStock(?array $itemIds = null): array
    {
        $where = $itemIds === null ? '' : ($itemIds === [] ? 'WHERE 1 = 0' : 'WHERE b.item_id IN (' . implode(',', array_map('intval', $itemIds)) . ')');
        $out = [];
        foreach ($this->db->all(
            "SELECT b.item_id, b.on_hand - COALESCE(r.qty, 0) AS available
             FROM " . Outlet::stock() . " b
             LEFT JOIN (SELECT inventory_item_id, SUM(qty) AS qty FROM pos_stock_reservations
                        WHERE " . Outlet::sql() . " AND status = 'active' AND expires_at > UTC_TIMESTAMP() GROUP BY inventory_item_id) r ON r.inventory_item_id = b.item_id
             $where"
        ) as $r) {
            $out[(int) $r['item_id']] = Decimal::round((string) $r['available'], 4);
        }

        return $out;
    }

    /**
     * Portions one recipe allows with the given stock (null = recipe empty → unlimited).
     * = the SMALLEST "available ÷ need" over every ingredient (the most limiting one),
     * truncated exactly (never rounded up). Quantities of the same ingredient that appear
     * on several lines are added up first.
     *
     * @param list<array{inventory_item_id: int, qty: string}> $recipe
     * @param array<int, string> $stock
     */
    public static function portions(array $recipe, array $stock): ?int
    {
        if ($recipe === []) {
            return null;
        }
        $min = null;
        foreach (self::perItem($recipe) as $itemId => $need) {
            $n = Decimal::floorDiv($stock[$itemId] ?? '0', $need);
            $min = $min === null ? $n : min($min, $n);
        }

        return $min;
    }

    /**
     * Every ingredient of one portion whose available stock is below what the portion needs.
     *
     * @param list<array{inventory_item_id: int, qty: string, name: string, unit: string}> $recipe
     * @param array<int, string> $stock
     * @return list<array{item_id: int, name: string, unit: string, available: string, required: string}>
     */
    public static function shortfall(array $recipe, array $stock): array
    {
        $names = [];
        foreach ($recipe as $line) {
            $names[$line['inventory_item_id']] = [$line['name'], $line['unit']];
        }
        $out = [];
        foreach (self::perItem($recipe) as $itemId => $need) {
            $avail = Decimal::max($stock[$itemId] ?? '0', '0');
            if (Decimal::cmp($avail, $need) < 0) {
                $out[] = ['item_id' => $itemId, 'name' => $names[$itemId][0], 'unit' => $names[$itemId][1], 'available' => Decimal::trim($avail), 'required' => Decimal::trim($need)];
            }
        }

        return $out;
    }

    /**
     * @param list<array{inventory_item_id: int, qty: string}> $recipe
     * @return array<int, string> item id → total need of one portion
     */
    private static function perItem(array $recipe): array
    {
        $need = [];
        foreach ($recipe as $line) {
            $id = $line['inventory_item_id'];
            $need[$id] = Decimal::add($need[$id] ?? '0', $line['qty'], 4);
        }

        return array_filter($need, static fn (string $q): bool => Decimal::isPositive($q));
    }

    /** @param list<array{inventory_item_id: int, qty: string}> $recipe @return list<array{item_id: int, qty: string}> */
    private static function compact(array $recipe): array
    {
        $out = [];
        foreach (self::perItem($recipe) as $id => $qty) {
            $out[] = ['item_id' => $id, 'qty' => Decimal::trim($qty)];
        }

        return $out;
    }

    /** "Tersedia / Habis" is set per outlet; without a row the product is available. SQL expression for pos_products p. */
    public static function onSale(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM pos_product_outlets po WHERE po.product_id = p.id AND po.is_available = 0 AND ' . Outlet::sql('po.outlet_id') . ')';
    }

    /**
     * The cashier's menu: everything the POS screen needs in one call.
     *
     * @return array<string, mixed>
     */
    public function menu(): array
    {
        $categories = array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => $c['name']],
            $this->db->all("SELECT id, name FROM pos_categories WHERE status = 'active' ORDER BY sort_order, name"));
        $products = $this->db->all(
            "SELECT p.*, " . self::onSale() . " AS on_sale FROM pos_products p LEFT JOIN pos_categories c ON c.id = p.category_id
             WHERE p.status = 'active' AND (p.category_id IS NULL OR c.status = 'active')
             ORDER BY p.is_featured DESC, p.name"
        );
        $pids = array_map(static fn (array $p): int => (int) $p['id'], $products);
        $variants = [];
        if ($pids !== []) {
            foreach ($this->db->all("SELECT * FROM pos_product_variants WHERE status = 'active' AND product_id IN (" . implode(',', $pids) . ') ORDER BY sort_order, price, name') as $v) {
                $variants[(int) $v['product_id']][] = $v;
            }
        }
        $groupMap = $this->effectiveGroupIds($pids);
        $allGroupIds = array_values(array_unique(array_merge([], ...array_values($groupMap ?: [[]]))));
        $groups = $this->groups($allGroupIds);
        $variantIds = array_map(static fn (array $v): int => (int) $v['id'], array_merge([], ...array_values($variants ?: [[]])));
        $addonIds = [];
        foreach ($groups as $g) {
            foreach ($g['addons'] as $a) {
                $addonIds[] = $a['id'];
            }
        }
        $productRecipes = $this->recipes('product', $pids);
        $variantRecipes = $this->recipes('variant', $variantIds);
        $addonRecipes = $this->recipes('addon', $addonIds);
        $stock = $this->availableStock();

        // Add-on availability (an add-on whose ingredients ran out is shown as "Habis").
        foreach ($groups as $gid => $g) {
            foreach ($g['addons'] as $i => $a) {
                $recipe = $addonRecipes[$a['id']] ?? [];
                $portions = self::portions($recipe, $stock);
                $groups[$gid]['addons'][$i]['available'] = $portions === null || $portions > 0;
                $groups[$gid]['addons'][$i]['recipe'] = self::compact($recipe);
                $groups[$gid]['addons'][$i]['short'] = $portions === 0 ? self::shortfall($recipe, $stock) : [];
            }
            $groups[$gid]['rule'] = self::ruleText($g);
        }

        // Stock of every ingredient used by the menu, so the cashier screen can check the WHOLE
        // cart (ingredients shared by several menu items) before an item is added.
        $used = [];
        foreach ([$productRecipes, $variantRecipes, $addonRecipes] as $set) {
            foreach ($set as $lines) {
                foreach ($lines as $l) {
                    $used[$l['inventory_item_id']] = ['name' => $l['name'], 'unit' => $l['unit']];
                }
            }
        }
        $stockOut = [];
        foreach ($used as $itemId => $info) {
            $stockOut[(string) $itemId] = $info + ['available' => Decimal::trim(Decimal::max($stock[$itemId] ?? '0', '0'))];
        }

        $out = [];
        foreach ($products as $p) {
            $pid = (int) $p['id'];
            $hasVariants = (bool) $p['has_variants'];
            $vs = [];
            $prices = [];
            foreach ($hasVariants ? ($variants[$pid] ?? []) : [] as $v) {
                $recipe = $variantRecipes[(int) $v['id']] ?? [];
                $portions = self::portions($recipe, $stock);
                $vs[] = [
                    'id' => (int) $v['id'],
                    'name' => $v['name'],
                    'price' => Decimal::trim((string) $v['price']),
                    'portions' => $portions,
                    'available' => $portions === null || $portions > 0,
                    'recipe' => self::compact($recipe),
                    'short' => $portions === 0 ? self::shortfall($recipe, $stock) : [],
                ];
                $prices[] = (string) $v['price'];
            }
            $short = [];
            $recipeOut = [];
            if ($hasVariants) {
                $available = array_filter($vs, static fn (array $v): bool => $v['available']) !== [];
                $portions = null;
                usort($prices, static fn (string $a, string $b): int => Decimal::cmp($a, $b));
                $priceFrom = $prices[0] ?? null;
                if (!$available) {
                    // Every variant is out: list each missing ingredient once (smallest need).
                    foreach ($vs as $v) {
                        foreach ($v['short'] as $s) {
                            if (!isset($short[$s['item_id']]) || Decimal::cmp($s['required'], $short[$s['item_id']]['required']) < 0) {
                                $short[$s['item_id']] = $s;
                            }
                        }
                    }
                    $short = array_values($short);
                }
            } else {
                $recipe = $productRecipes[$pid] ?? [];
                $portions = self::portions($recipe, $stock);
                $available = $portions === null || $portions > 0;
                $priceFrom = $p['price'] !== null ? (string) $p['price'] : null;
                $recipeOut = self::compact($recipe);
                $short = $portions === 0 ? self::shortfall($recipe, $stock) : [];
            }
            $sellable = $hasVariants ? $vs !== [] : $p['price'] !== null;
            if (!$sellable) {
                continue; // incomplete product: not shown on the cashier screen
            }
            $out[] = [
                'id' => $pid,
                'category_id' => $p['category_id'] === null ? null : (int) $p['category_id'],
                'name' => $p['name'],
                'description' => $p['description'],
                'photo' => $p['photo'],
                'has_variants' => $hasVariants,
                'price' => $priceFrom !== null ? Decimal::trim($priceFrom) : null,
                'price_is_from' => $hasVariants && count(array_unique($prices)) > 1,
                'variants' => $vs,
                'group_ids' => $groupMap[$pid] ?? [],
                'requires_choice' => $hasVariants || array_filter($groupMap[$pid] ?? [], static fn (int $gid): bool => isset($groups[$gid]) && $groups[$gid]['addons'] !== []) !== [],
                'portions' => $portions,
                'recipe' => $recipeOut,
                'available' => (bool) $p['on_sale'] && $available,
                'sold_out_reason' => !(bool) $p['on_sale'] ? 'manual' : (!$available ? 'stock' : null),
                'short' => $short,
                // Popular = switched on in Backoffice; those products are always at the top.
                'is_popular' => (bool) $p['is_featured'],
            ];
        }

        return ['categories' => $categories, 'products' => $out, 'groups' => array_values($groups), 'stock' => (object) $stockOut];
    }
}
