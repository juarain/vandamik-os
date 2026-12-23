<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Support;

/**
 * READ-ONLY view of the shared stock (owned by Inventory & Purchase).
 * POS has no endpoint that adds stock, edits balances, adjusts or receives goods.
 */
final class StockView
{
    public function __construct(private readonly Db $db, private readonly Actor $actor)
    {
    }

    public function list(?string $search, ?int $categoryId, ?string $status): array
    {
        $this->actor->require('stock.view');
        $where = ["i.status = 'active'"];
        $params = [];
        if ($search !== null) {
            $where[] = 'i.name LIKE ?';
            $params[] = Support::like($search);
        }
        if ($categoryId !== null) {
            $where[] = 'i.category_id = ?';
            $params[] = $categoryId;
        }
        $rows = $this->db->all(
            "SELECT i.id, i.name, i.min_stock, i.category_id, c.name AS category_name, u.code AS unit, COALESCE(b.on_hand, 0) AS on_hand, b.updated_at,
                    COALESCE(r.qty, 0) AS reserved
             FROM inventory_items i
             JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id
             LEFT JOIN " . Outlet::stock() . " b ON b.item_id = i.id
             LEFT JOIN (SELECT inventory_item_id, SUM(qty) AS qty FROM pos_stock_reservations
                        WHERE " . Outlet::sql() . " AND status = 'active' AND expires_at > UTC_TIMESTAMP() GROUP BY inventory_item_id) r ON r.inventory_item_id = i.id
             WHERE " . implode(' AND ', $where) . ' ORDER BY i.name',
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $onHand = (string) $r['on_hand'];
            $min = (string) $r['min_stock'];
            $st = !Decimal::isPositive($onHand) ? 'out' : (Decimal::isPositive($min) && Decimal::cmp($onHand, $min) <= 0 ? 'low' : 'safe');
            if ($status !== null && $st !== $status) {
                continue;
            }
            $out[] = [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
                'category_name' => $r['category_name'],
                'unit' => $r['unit'],
                'on_hand' => Decimal::trim($onHand),
                'reserved' => Decimal::trim((string) $r['reserved']),
                'available' => Decimal::trim(Decimal::sub($onHand, (string) $r['reserved'], 4)),
                'min_stock' => Decimal::trim($min),
                'status' => $st,
                'updated_at' => $r['updated_at'],
            ];
        }

        return $out;
    }

    public function categories(): array
    {
        $this->actor->require('stock.view');

        return array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => $c['name']],
            $this->db->all("SELECT id, name FROM inventory_categories WHERE status = 'active' ORDER BY sort_order, name"));
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function movements(int $itemId, int $limit, int $offset): array
    {
        $this->actor->require('stock.history', 'Anda tidak memiliki izin melihat riwayat stok.');
        if ($this->db->one('SELECT id FROM inventory_items WHERE id = ?', [$itemId]) === null) {
            throw ApiException::notFound('Bahan tidak ditemukan.');
        }
        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_stock_movements WHERE item_id = ? AND ' . Outlet::sql(), [$itemId]);

        return ['total' => $total, 'items' => array_map(static fn (array $m): array => [
            'id' => (int) $m['id'],
            'outlet_name' => Outlet::name($m['outlet_id']),
            'type' => $m['movement_type'],
            'qty_change' => Decimal::trim((string) $m['qty_change']),
            'balance_after' => Decimal::trim((string) $m['balance_after']),
            'balance_before' => Decimal::trim(Decimal::sub((string) $m['balance_after'], (string) $m['qty_change'], 4)),
            'unit' => $m['unit_code'],
            'source_module' => $m['source_module'],
            'source_type' => $m['source_type'],
            'source_ref' => $m['source_ref'],
            'reason' => $m['reason'],
            'by' => $m['created_by_name'],
            'at' => $m['created_at'],
        ], $this->db->all("SELECT * FROM inventory_stock_movements WHERE item_id = ? AND " . Outlet::sql() . " ORDER BY id DESC LIMIT $limit OFFSET $offset", [$itemId]))];
    }
}
