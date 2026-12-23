<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Input;

/**
 * Turns a cart sent by the browser into a priced, validated order with its exact
 * raw-material requirements. Prices, add-on rules and recipes always come from
 * the database — never from the request.
 *
 * Requirement of one cart line =
 *     qty × ( BOM of the variant (or of the product when it has no variants)
 *             + Σ add-on qty × BOM of that add-on )
 * summed per inventory item (base unit, DECIMAL(18,4)).
 */
final class OrderBuilder
{
    public const MAX_LINES = 100;

    public function __construct(private readonly Db $db, private readonly Catalog $catalog)
    {
    }

    /**
     * @param list<mixed> $rawItems
     * @return array{lines: list<array<string, mixed>>, subtotal: string, discount_type: string, discount_value: string,
     *               discount_amount: string, total: string, requirements: array<int, string>}
     */
    public function build(array $rawItems, string $discountType, ?string $discountValue, bool $canDiscount): array
    {
        $errors = [];
        if ($rawItems === []) {
            throw ApiException::validation(['items' => 'Keranjang masih kosong.']);
        }
        if (count($rawItems) > self::MAX_LINES) {
            throw ApiException::validation(['items' => 'Maksimal ' . self::MAX_LINES . ' baris per transaksi.']);
        }

        // ---- parse
        $parsed = [];
        foreach ($rawItems as $i => $raw) {
            $in = new Input(is_array($raw) ? $raw : []);
            $productId = $in->int('product_id', true, 1, PHP_INT_MAX, 'Produk');
            $variantId = $in->int('variant_id', false, 1, PHP_INT_MAX, 'Variasi');
            $qty = $in->int('qty', true, 1, 999, 'Jumlah');
            $note = $in->str('note', 255, false, 'Catatan');
            $addons = [];
            foreach ($in->list('addons', false, 30, 'Add-on') as $j => $a) {
                $ain = new Input(is_array($a) ? $a : []);
                $aid = $ain->int('addon_id', true, 1, PHP_INT_MAX, 'Add-on');
                $aqty = $ain->int('qty', false, 1, 99, 'Jumlah add-on') ?? 1;
                if (!$ain->ok() || $aid === null) {
                    $errors["items.$i.addons"] = 'Pilihan add-on tidak valid.';
                    continue;
                }
                if (isset($addons[$aid])) {
                    $errors["items.$i.addons"] = 'Add-on yang sama dipilih dua kali.';
                    continue;
                }
                $addons[$aid] = $aqty;
            }
            if (!$in->ok() || $productId === null || $qty === null) {
                try {
                    $in->done();
                } catch (ApiException $e) {
                    foreach ($e->details['fields'] ?? [] as $k => $msg) {
                        $errors["items.$i.$k"] = $msg;
                    }
                }
                continue;
            }
            $parsed[$i] = ['product_id' => $productId, 'variant_id' => $variantId, 'qty' => $qty, 'note' => $note, 'addons' => $addons];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        // ---- load everything once
        $productIds = array_values(array_unique(array_column($parsed, 'product_id')));
        $products = [];
        foreach ($this->db->all(
            'SELECT p.*, ' . Catalog::onSale() . ' AS on_sale, c.name AS category_name, c.status AS category_status FROM pos_products p
             LEFT JOIN pos_categories c ON c.id = p.category_id WHERE p.id IN (' . implode(',', $productIds) . ')'
        ) as $p) {
            $products[(int) $p['id']] = $p;
        }
        $variants = [];
        foreach ($this->db->all('SELECT * FROM pos_product_variants WHERE product_id IN (' . implode(',', $productIds) . ')') as $v) {
            $variants[(int) $v['id']] = $v;
        }
        $groupMap = $this->catalog->effectiveGroupIds($productIds);
        $groups = $this->catalog->groups(array_values(array_unique(array_merge([], ...array_values($groupMap ?: [[]])))));
        $addonIndex = [];
        foreach ($groups as $g) {
            foreach ($g['addons'] as $a) {
                $addonIndex[$a['id']] = $a + ['group' => $g];
            }
        }

        $variantIds = array_values(array_filter(array_column($parsed, 'variant_id')));
        $addonIds = array_values(array_unique(array_merge([], ...array_map(static fn (array $p): array => array_keys($p['addons']), array_values($parsed)))));
        $recipes = [
            'product' => $this->catalog->recipes('product', $productIds),
            'variant' => $this->catalog->recipes('variant', $variantIds),
            'addon' => $this->catalog->recipes('addon', $addonIds),
        ];

        // ---- validate & price each line
        $lines = [];
        $requirements = [];
        $subtotal = '0.00';
        foreach ($parsed as $i => $line) {
            $p = $products[$line['product_id']] ?? null;
            if ($p === null || $p['status'] !== 'active' || ($p['category_id'] !== null && $p['category_status'] !== 'active')) {
                $errors["items.$i.product_id"] = 'Produk tidak ditemukan atau sudah diarsipkan.';
                continue;
            }
            $label = (string) $p['name'];
            if (!(bool) $p['on_sale']) {
                $errors["items.$i.product_id"] = $label . ' sedang ditandai habis.';
                continue;
            }

            $variant = null;
            if ((bool) $p['has_variants']) {
                $variant = $line['variant_id'] !== null ? ($variants[$line['variant_id']] ?? null) : null;
                if ($variant === null || (int) $variant['product_id'] !== (int) $p['id']) {
                    $errors["items.$i.variant_id"] = 'Pilih variasi untuk ' . $label . '.';
                    continue;
                }
                if ($variant['status'] !== 'active') {
                    $errors["items.$i.variant_id"] = 'Variasi ' . $variant['name'] . ' sudah tidak dijual.';
                    continue;
                }
                $unitPrice = (string) $variant['price'];
                $label .= ' — ' . $variant['name'];
            } else {
                if ($line['variant_id'] !== null) {
                    $errors["items.$i.variant_id"] = $label . ' tidak memiliki variasi.';
                    continue;
                }
                if ($p['price'] === null) {
                    $errors["items.$i.product_id"] = $label . ' belum memiliki harga.';
                    continue;
                }
                $unitPrice = (string) $p['price'];
            }

            // add-ons: must belong to a group that applies to this product
            $applicable = array_flip($groupMap[(int) $p['id']] ?? []);
            $chosen = [];
            $perGroup = [];
            $addonsPerUnit = '0.00';
            foreach ($line['addons'] as $addonId => $aqty) {
                $a = $addonIndex[$addonId] ?? null;
                if ($a === null || !isset($applicable[$a['group_id']])) {
                    $errors["items.$i.addons"] = 'Add-on tidak tersedia untuk ' . $label . '.';
                    continue 2;
                }
                if ($aqty > $a['max_qty']) {
                    $errors["items.$i.addons"] = $a['name'] . ' maksimal ' . $a['max_qty'] . '× per porsi.';
                    continue 2;
                }
                $perGroup[$a['group_id']] = ($perGroup[$a['group_id']] ?? 0) + 1;
                $chosen[] = ['addon_id' => $addonId, 'group_id' => $a['group_id'], 'group_name' => $a['group']['name'], 'name' => $a['name'], 'qty' => $aqty, 'unit_price' => Decimal::round($a['price'], 2)];
                $addonsPerUnit = Decimal::add($addonsPerUnit, Decimal::mul($a['price'], (string) $aqty, 2), 2);
            }
            foreach (array_keys($applicable) as $gid) {
                $g = $groups[$gid] ?? null;
                if ($g === null || $g['addons'] === []) {
                    continue;
                }
                $count = $perGroup[$gid] ?? 0;
                $min = max($g['min_select'], $g['is_required'] ? 1 : 0);
                $max = $g['selection'] === 'single' ? 1 : $g['max_select'];
                if ($count < $min) {
                    $errors["items.$i.addons"] = $label . ': pilih ' . ($min === 1 ? '1' : 'minimal ' . $min) . ' di "' . $g['name'] . '".';
                    continue 2;
                }
                if ($max > 0 && $count > $max) {
                    $errors["items.$i.addons"] = $label . ': maksimal ' . $max . ' pilihan di "' . $g['name'] . '".';
                    continue 2;
                }
                if ($g['selection'] === 'single') {
                    foreach ($chosen as $c) {
                        if ($c['group_id'] === $gid && $c['qty'] > 1) {
                            $errors["items.$i.addons"] = $label . ': "' . $g['name'] . '" hanya boleh 1.';
                            continue 3;
                        }
                    }
                }
            }

            // BOM: variant (or product) + add-ons, per one portion
            $perUnit = [];
            $snapshot = [];
            $base = $variant !== null ? ($recipes['variant'][(int) $variant['id']] ?? []) : ($recipes['product'][(int) $p['id']] ?? []);
            foreach ($base as $r) {
                $perUnit[$r['inventory_item_id']] = Decimal::add($perUnit[$r['inventory_item_id']] ?? '0', $r['qty'], 4);
                $snapshot[] = ['inventory_item_id' => $r['inventory_item_id'], 'name' => $r['name'], 'unit' => $r['unit'], 'per_unit' => Decimal::trim($r['qty']), 'source' => $variant !== null ? 'variasi ' . $variant['name'] : 'produk'];
            }
            foreach ($chosen as $c) {
                foreach ($recipes['addon'][$c['addon_id']] ?? [] as $r) {
                    $q = Decimal::mul($r['qty'], (string) $c['qty'], 4);
                    $perUnit[$r['inventory_item_id']] = Decimal::add($perUnit[$r['inventory_item_id']] ?? '0', $q, 4);
                    $snapshot[] = ['inventory_item_id' => $r['inventory_item_id'], 'name' => $r['name'], 'unit' => $r['unit'], 'per_unit' => Decimal::trim($q), 'source' => 'add-on ' . $c['name'] . ($c['qty'] > 1 ? ' ×' . $c['qty'] : '')];
                }
            }
            foreach ($perUnit as $itemId => $q) {
                $requirements[$itemId] = Decimal::add($requirements[$itemId] ?? '0', Decimal::mul($q, (string) $line['qty'], 4), 4);
            }

            $lineTotal = Decimal::mul(Decimal::add($unitPrice, $addonsPerUnit, 2), (string) $line['qty'], 2);
            $subtotal = Decimal::add($subtotal, $lineTotal, 2);
            $lines[] = [
                'product_id' => (int) $p['id'],
                'variant_id' => $variant !== null ? (int) $variant['id'] : null,
                'product_name' => (string) $p['name'],
                'variant_name' => $variant !== null ? (string) $variant['name'] : null,
                'category_id' => $p['category_id'] === null ? null : (int) $p['category_id'],
                'category_name' => $p['category_name'],
                'qty' => $line['qty'],
                'unit_price' => Decimal::round($unitPrice, 2),
                'addons_per_unit' => $addonsPerUnit,
                'line_total' => $lineTotal,
                'note' => $line['note'],
                'addons' => $chosen,
                'bom_snapshot' => ['per_unit' => $snapshot, 'qty' => $line['qty']],
            ];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        // ---- discount
        $discountAmount = '0.00';
        $value = '0.00';
        if ($discountType !== 'none') {
            if (!$canDiscount) {
                throw ApiException::forbidden('Diskon di kasir sedang dimatikan oleh Owner. Hapus diskon lalu bayar lagi.', 'permission_denied');
            }
            $value = Decimal::parse($discountValue ?? '', 2);
            if ($value === null || !Decimal::isPositive($value)) {
                throw ApiException::validation(['discount' => 'Isi nilai diskon.']);
            }
            if ($discountType === 'percent') {
                if (Decimal::cmp($value, '100') > 0) {
                    throw ApiException::validation(['discount' => 'Diskon maksimal 100%.']);
                }
                $discountAmount = Decimal::round(Decimal::div(Decimal::mul($subtotal, $value, 4), '100', 4), 0);
                $discountAmount = Decimal::round($discountAmount, 2);
            } else {
                if (Decimal::cmp($value, $subtotal) > 0) {
                    throw ApiException::validation(['discount' => 'Diskon melebihi subtotal.']);
                }
                $discountAmount = $value;
            }
        }

        ksort($requirements);

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_type' => $discountType,
            'discount_value' => $value,
            'discount_amount' => $discountAmount,
            'total' => Decimal::sub($subtotal, $discountAmount, 2),
            'requirements' => $requirements,
        ];
    }
}
