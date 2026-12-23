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

/**
 * Request Order = the PLAN: which raw materials to order, how much, at roughly what price,
 * and from which supplier. It never touches stock and is never counted as a purchase.
 *
 * A supplier is chosen first; only the raw materials of that supplier (SupplierItems) may be ordered and their
 * standard price is filled in by the server. Name, unit and price are copied onto the order (snapshot).
 *
 *   open ("Menunggu konfirmasi", also listed in Pembelian) ──"Konfirmasi jadi pembelian" (PurchaseService::create with request_order_id)──▶ purchased
 *     └──cancel──▶ cancelled                purchased ◀── back to open if that purchase is cancelled/rejected
 */
final class RequestOrderService
{
    public const STATUS_LABELS = [
        'open' => 'Menunggu konfirmasi',
        'purchased' => 'Sudah diproses',
        'cancelled' => 'Dibatalkan',
    ];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int} */
    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $this->actor->require('purchase.create', 'Anda tidak memiliki izin membuka Request Order.');
        $where = [Outlet::sql('r.outlet_id')];
        $params = [];
        if (!$this->actor->can('purchase.view_all') || ($f['mine'] ?? false)) {
            $where[] = 'r.created_by = ?';
            $params[] = $this->actor->userId;
        }
        if (!empty($f['status']) && isset(self::STATUS_LABELS[$f['status']])) {
            $where[] = 'r.status = ?';
            $params[] = $f['status'];
        }
        if (!empty($f['search'])) {
            $like = Support::like((string) $f['search']);
            $where[] = '(r.ro_no LIKE ? OR r.supplier_name LIKE ? OR r.store_name LIKE ? OR EXISTS (SELECT 1 FROM inventory_request_order_items x WHERE x.request_order_id = r.id AND x.item_name LIKE ?))';
            array_push($params, $like, $like, $like, $like);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_request_orders r $sql", $params);
        $rows = $this->db->all(
            "SELECT r.*, p.purchase_no, p.status AS purchase_status, p.total AS purchase_total,
                    (SELECT COUNT(*) FROM inventory_request_order_items i WHERE i.request_order_id = r.id) AS line_count,
                    (SELECT GROUP_CONCAT(i.item_name ORDER BY i.line_no SEPARATOR ', ') FROM inventory_request_order_items i WHERE i.request_order_id = r.id) AS items_text
             FROM inventory_request_orders r LEFT JOIN inventory_purchases p ON p.id = r.purchase_id
             $sql ORDER BY r.status = 'open' DESC, r.order_date DESC, r.id DESC LIMIT $limit OFFSET $offset",
            $params
        );

        return ['items' => array_map(fn (array $r): array => $this->summary($r), $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        $r = $this->visible($id);
        $p = $r['purchase_id'] !== null ? $this->db->one('SELECT purchase_no, status, total FROM inventory_purchases WHERE id = ?', [(int) $r['purchase_id']]) : null;
        $r['purchase_no'] = $p['purchase_no'] ?? null;
        $r['purchase_status'] = $p['status'] ?? null;
        $r['purchase_total'] = $p['total'] ?? null;
        $lines = $this->db->all('SELECT * FROM inventory_request_order_items WHERE request_order_id = ? ORDER BY line_no', [$id]);
        $mine = (int) $r['created_by'] === $this->actor->userId;
        $open = $r['status'] === 'open';

        $branch = Outlet::get((int) $r['outlet_id']);

        return $this->summary($r) + [
            // For the order picture sent to the supplier: where to deliver, from the branch data in the Portal.
            'branch' => [
                'name' => Outlet::fullName($r['outlet_id']),
                'location' => ($branch['location_text'] ?? '') !== '' ? $branch['location_text'] : null,
                'location_kind' => $branch['location_kind'] ?? null,
                'phone' => ($branch['phone'] ?? '') !== '' ? $branch['phone'] : null,
            ],
            'notes' => $r['notes'],
            'cancel_reason' => $r['cancel_reason'],
            'closed_at' => $r['closed_at'],
            'closed_by_name' => $r['closed_by_name'],
            'version' => (int) $r['version'],
            'lines' => array_map(static fn (array $l): array => [
                'id' => (int) $l['id'],
                'item_id' => (int) $l['item_id'],
                'item_name' => $l['item_name'],
                'base_unit' => $l['base_unit_code'],
                'unit_ref' => $l['unit_ref'],
                'unit_label' => $l['unit_label'],
                'unit_factor' => Decimal::trim((string) $l['unit_factor']),
                'qty' => Decimal::trim((string) $l['qty']),
                'qty_base' => Decimal::trim((string) $l['qty_base']),
                'est_price' => Decimal::trim((string) $l['est_price']),
                'std_price' => $l['std_price'] === null ? null : Decimal::trim((string) $l['std_price']),
                'subtotal' => Decimal::trim((string) $l['subtotal']),
                'notes' => $l['notes'],
            ], $lines),
            'can' => [
                'price' => $this->mayPrice(),
                'edit' => $open && ($mine || $this->actor->can('purchase.review')),
                'cancel' => $open && ($mine || $this->actor->can('purchase.review')),
                'purchase' => $open && ($mine || $this->actor->can('purchase.view_all')),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function create(array $data): array
    {
        $this->actor->require('purchase.create', 'Anda tidak memiliki izin membuat Request Order.');
        $outletId = Outlet::id();
        $clean = $this->validate($data);
        $id = $this->db->transaction(function () use ($clean, $outletId): int {
            $number = Support::nextNumber($this->db, 'inventory_sequences', 'RO', 'RO');
            $id = $this->db->insert(
                'INSERT INTO inventory_request_orders (outlet_id, ro_no, order_date, supplier_id, supplier_name, store_name, est_total, notes, created_by, created_by_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$outletId, $number, $clean['order_date'], $clean['supplier_id'], $clean['supplier_name'], $clean['store_name'], $clean['est_total'], $clean['notes'], $this->actor->userId, $this->actor->name]
            );
            $this->insertLines($id, $clean['lines']);
            $this->audit->record('request_order.created', 'request_order', $id, $number, ['estimate' => $clean['est_total'], 'lines' => count($clean['lines'])]);

            return $id;
        });

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function update(int $id, array $data): array
    {
        $row = $this->visible($id);
        $clean = $this->validate($data, $row);
        $version = (new Input($data))->int('version', false, 1);
        $this->db->transaction(function () use ($id, $clean, $version): void {
            $r = $this->lock($id);
            if (!$this->get($id)['can']['edit']) {
                throw ApiException::forbidden('Request Order ini tidak dapat diubah lagi.', 'request_order_closed');
            }
            if ($version !== null && $version !== (int) $r['version']) {
                throw ApiException::conflict('Request Order ini baru saja diubah orang lain. Muat ulang halaman lalu ulangi.', 'stale_version');
            }
            $this->db->run(
                'UPDATE inventory_request_orders SET order_date = ?, supplier_id = ?, supplier_name = ?, store_name = ?, est_total = ?, notes = ?, version = version + 1 WHERE id = ?',
                [$clean['order_date'], $clean['supplier_id'], $clean['supplier_name'], $clean['store_name'], $clean['est_total'], $clean['notes'], $id]
            );
            $this->db->run('DELETE FROM inventory_request_order_items WHERE request_order_id = ?', [$id]);
            $this->insertLines($id, $clean['lines']);
            $this->audit->record('request_order.updated', 'request_order', $id, (string) $r['ro_no'], [
                'before' => Decimal::trim((string) $r['est_total']), 'after' => $clean['est_total'], 'lines' => count($clean['lines']),
            ]);
        });

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function cancel(int $id, array $data): array
    {
        $this->visible($id);
        $in = new Input($data);
        $reason = $in->str('reason', 255, false, 'Alasan');
        $in->done();
        $this->db->transaction(function () use ($id, $reason): void {
            $r = $this->lock($id);
            if (!$this->get($id)['can']['cancel']) {
                throw ApiException::forbidden('Request Order ini tidak dapat dibatalkan.', 'request_order_closed');
            }
            $this->db->run(
                "UPDATE inventory_request_orders SET status = 'cancelled', cancel_reason = ?, closed_at = UTC_TIMESTAMP(), closed_by_name = ?, version = version + 1 WHERE id = ?",
                [$reason, $this->actor->name, $id]
            );
            $this->audit->record('request_order.cancelled', 'request_order', $id, (string) $r['ro_no'], ['reason' => $reason]);
        });

        return $this->get($id);
    }

    // ================================================================ helpers

    /** May this user type another price on one order? (the standard price of the supplier stays the same) */
    private function mayPrice(): bool
    {
        return $this->actor->can('purchase.review');
    }

    /**
     * @param array<string, mixed>|null $row the order being changed
     * @return array<string, mixed>
     */
    private function validate(array $data, ?array $row = null): array
    {
        $in = new Input($data);
        $date = $in->date('order_date', false, 'Tanggal') ?? Support::today();
        $seller = LineInput::seller($this->db, $in, false);
        $seller['store_name'] = null;
        if ($seller['supplier_id'] === null && $in->ok()) {
            $in->error('supplier_id', 'Pilih supplier/pabrik dulu. Bahan yang muncul mengikuti supplier.');
        }
        $links = $seller['supplier_id'] === null ? [] : (new SupplierItems($this->db, $this->actor))->map($seller['supplier_id']);
        if ($seller['supplier_id'] !== null && $links === [] && $in->ok()) {
            $in->error('supplier_id', 'Supplier ini belum punya daftar bahan. Minta Admin mengaturnya di Data Bahan → Supplier.');
        }
        $notes = $in->str('notes', 1000, false, 'Catatan');
        $raw = $in->list('lines', true, 100, 'Daftar bahan');
        $checked = LineInput::validate($this->db, $in, $raw, 'est_price', false, 'Estimasi harga', $seller['supplier_id'] === null ? null : $links);
        [$lines, $total] = $this->price($checked['lines'], $links, $row);
        if ($raw !== [] && $checked['lines'] === [] && $in->ok()) {
            $in->error('lines', 'Tambahkan minimal satu bahan.');
        }
        $in->done();

        return $seller + [
            'order_date' => $date,
            'notes' => $notes,
            'lines' => $lines,
            'est_total' => $total,
        ];
    }

    /**
     * The standard price of the supplier is leading. Only someone who may review purchases can use another price
     * on this one order. A line that was already on the order keeps the price it was saved with.
     *
     * @param list<array<string, mixed>> $lines
     * @param array<int, array<string, mixed>> $links
     * @param array<string, mixed>|null $row
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function price(array $lines, array $links, ?array $row): array
    {
        $saved = [];
        if ($row !== null) {
            foreach ($this->db->all('SELECT item_id, unit_ref, est_price, std_price FROM inventory_request_order_items WHERE request_order_id = ?', [(int) $row['id']]) as $l) {
                $saved[(int) $l['item_id'] . ':' . $l['unit_ref']] = $l;
            }
        }
        $total = '0.00';
        foreach ($lines as &$l) {
            $old = $saved[$l['item_id'] . ':' . $l['unit_ref']] ?? null;
            $std = $old !== null && $old['std_price'] !== null
                ? (string) $old['std_price']
                : SupplierItems::priceFor($links[$l['item_id']] ?? ['price' => null], $l['unit_factor']);
            if (!$this->mayPrice()) {
                $l['price'] = $old !== null && Decimal::isPositive((string) $old['est_price']) ? (string) $old['est_price'] : ($std ?? $l['price']);
            }
            $l['std_price'] = $std;
            $l['subtotal'] = Decimal::mul((string) $l['qty'], (string) $l['price'], 2);
            $total = Decimal::add($total, $l['subtotal'], 2);
        }

        return [$lines, $total];
    }

    /** @param list<array<string, mixed>> $lines */
    private function insertLines(int $id, array $lines): void
    {
        foreach ($lines as $i => $l) {
            $this->db->run(
                'INSERT INTO inventory_request_order_items
                   (request_order_id, line_no, item_id, item_name, base_unit_code, unit_label, unit_ref, unit_factor, qty, qty_base, est_price, std_price, subtotal, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $i + 1, $l['item_id'], $l['item_name'], $l['base_unit_code'], $l['unit_label'], $l['unit_ref'], $l['unit_factor'], $l['qty'], $l['qty_base'], $l['price'], $l['std_price'], $l['subtotal'], $l['notes']]
            );
        }
    }

    /** @return array<string, mixed> */
    private function visible(int $id): array
    {
        $this->actor->require('purchase.create', 'Anda tidak memiliki izin membuka Request Order.');
        $r = $this->db->one('SELECT * FROM inventory_request_orders WHERE id = ?', [$id]);
        if ($r !== null) {
            Outlet::check($r['outlet_id'], 'Request Order tidak ditemukan.');
        }
        if ($r === null || (!$this->actor->can('purchase.view_all') && (int) $r['created_by'] !== $this->actor->userId)) {
            throw ApiException::notFound('Request Order tidak ditemukan.');
        }

        return $r;
    }

    /** @return array<string, mixed> */
    private function lock(int $id): array
    {
        return $this->db->one('SELECT * FROM inventory_request_orders WHERE id = ? FOR UPDATE', [$id])
            ?? throw ApiException::notFound('Request Order tidak ditemukan.');
    }

    /** @param array<string, mixed> $r */
    private function summary(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'number' => $r['ro_no'],
            'outlet_id' => (int) $r['outlet_id'],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'order_date' => $r['order_date'],
            'status' => $r['status'],
            'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
            'supplier_id' => $r['supplier_id'] === null ? null : (int) $r['supplier_id'],
            'supplier_name' => $r['supplier_name'],
            'store_name' => $r['store_name'],
            'seller' => $r['supplier_name'] ?? $r['store_name'],
            'est_total' => Decimal::trim((string) $r['est_total']),
            'line_count' => isset($r['line_count']) ? (int) $r['line_count'] : null,
            'items_text' => $r['items_text'] ?? null,
            'purchase_id' => $r['purchase_id'] === null ? null : (int) $r['purchase_id'],
            'purchase_no' => $r['purchase_no'] ?? null,
            'purchase_status' => $r['purchase_status'] ?? null,
            'purchase_status_label' => isset($r['purchase_status']) ? (PurchaseService::STATUS_LABELS[$r['purchase_status']] ?? $r['purchase_status']) : null,
            'purchase_total' => isset($r['purchase_total']) ? Decimal::trim((string) $r['purchase_total']) : null,
            'created_by' => (int) $r['created_by'],
            'created_by_name' => $r['created_by_name'],
            'is_mine' => (int) $r['created_by'] === $this->actor->userId,
            'created_at' => $r['created_at'],
        ];
    }
}
