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
use VanDamik\Inventory\Core\Upload;
use VanDamik\Inventory\Stock\StockLedger;

/**
 * Purchases and goods receiving.
 *
 *   draft ──submit──▶ submitted ──approve──▶ approved ──receive──▶ partially_received ──receive──▶ received
 *     ▲                 │  │  └──reject──▶ rejected                     └──close (sisa tidak datang)──▶ received
 *     └──── returned ◀──┘  └──receive (approve + terima sekaligus)
 *   draft/returned/submitted/approved (belum ada penerimaan) ──cancel──▶ cancelled
 *
 * Stock increases ONLY when goods are received (inventory_receivings), by the
 * quantity actually received, through StockLedger. Entering a purchase never
 * touches stock (unless the Owner turns on auto_receive_on_submit, or an Admin
 * chooses "Simpan & masukkan ke stok" = action "receive": create + submit +
 * receive every line, in one database transaction).
 *
 * A purchase may come from a Request Order (the plan). Creating it marks the plan
 * "purchased"; cancelling/rejecting the purchase gives the plan back ("open").
 */
final class PurchaseService
{
    public const STATUS_LABELS = [
        'draft' => 'Draft',
        'submitted' => 'Menunggu dicek',
        'returned' => 'Perlu Revisi',
        'approved' => 'Disetujui',
        'partially_received' => 'Diterima Sebagian',
        'received' => 'Diterima Lengkap',
        'rejected' => 'Ditolak',
        'cancelled' => 'Dibatalkan',
    ];

    private const MAX_RECEIPT_BYTES = 5 * 1048576;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly string $uploadDir,
    ) {
    }

    // ================================================================ reading

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int} */
    public function list(array $filters, int $limit, int $offset, int $page): array
    {
        $this->actor->require('purchase.create');
        $where = [Outlet::sql('p.outlet_id')];
        $params = [];
        if (!$this->actor->can('purchase.view_all') || ($filters['mine'] ?? false)) {
            $where[] = 'p.created_by = ?';
            $params[] = $this->actor->userId;
        } elseif (!$this->actor->isOwner()) {
            // Someone else's draft is private to its author.
            $where[] = "(p.status <> 'draft' OR p.created_by = ?)";
            $params[] = $this->actor->userId;
        }
        if (!empty($filters['status'])) {
            $statuses = array_values(array_intersect(explode(',', (string) $filters['status']), array_keys(self::STATUS_LABELS)));
            if ($statuses !== []) {
                $where[] = 'p.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
                array_push($params, ...$statuses);
            }
        }
        if (!empty($filters['supplier_id'])) {
            $where[] = 'p.supplier_id = ?';
            $params[] = (int) $filters['supplier_id'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'p.purchase_date >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'p.purchase_date <= ?';
            $params[] = $filters['to'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(p.purchase_no LIKE ? OR p.invoice_no LIKE ? OR p.supplier_name LIKE ? OR p.store_name LIKE ?)';
            $like = Support::like((string) $filters['search']);
            array_push($params, $like, $like, $like, $like);
        }
        $sqlWhere = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_purchases p $sqlWhere", $params);
        $rows = $this->db->all(
            "SELECT p.*, (SELECT COUNT(*) FROM inventory_purchase_items pi WHERE pi.purchase_id = p.id) AS line_count
             FROM inventory_purchases p $sqlWhere
             ORDER BY FIELD(p.status, 'submitted', 'returned', 'draft', 'approved', 'partially_received') = 0, p.purchase_date DESC, p.id DESC
             LIMIT $limit OFFSET $offset",
            $params
        );

        return [
            'items' => array_map(fn (array $r): array => $this->summaryRow($r), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $limit,
        ];
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        $p = $this->visible($id);
        $lines = $this->db->all('SELECT * FROM inventory_purchase_items WHERE purchase_id = ? ORDER BY line_no', [$id]);
        $receivings = $this->db->all('SELECT * FROM inventory_receivings WHERE purchase_id = ? ORDER BY id', [$id]);
        $receivingItems = [];
        if ($receivings !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $receivings);
            foreach ($this->db->all(
                'SELECT ri.*, pi.item_name, pi.unit_label, pi.base_unit_code FROM inventory_receiving_items ri
                 JOIN inventory_purchase_items pi ON pi.id = ri.purchase_item_id
                 WHERE ri.receiving_id IN (' . implode(',', $ids) . ') ORDER BY ri.id'
            ) as $ri) {
                $receivingItems[(int) $ri['receiving_id']][] = [
                    'purchase_item_id' => (int) $ri['purchase_item_id'],
                    'item_name' => $ri['item_name'],
                    'qty_received' => Decimal::trim((string) $ri['qty_received']),
                    'unit_label' => $ri['unit_label'],
                    'qty_received_base' => Decimal::trim((string) $ri['qty_received_base']),
                    'base_unit' => $ri['base_unit_code'],
                    'qty_rejected' => Decimal::trim((string) $ri['qty_rejected']),
                    'condition_note' => $ri['condition_note'],
                ];
            }
        }
        $logs = $this->db->all('SELECT * FROM inventory_purchase_status_logs WHERE purchase_id = ? ORDER BY id', [$id]);
        $duplicates = $p['invoice_no'] !== null ? $this->findDuplicates($p['supplier_id'] === null ? null : (int) $p['supplier_id'], $p['store_name'], (string) $p['invoice_no'], (string) $p['purchase_date'], $id, (int) $p['outlet_id']) : [];

        return $this->summaryRow($p) + [
            'notes' => $p['notes'],
            'review_note' => $p['review_note'],
            'subtotal' => Decimal::trim((string) $p['subtotal']),
            'extra_cost' => Decimal::trim((string) $p['extra_cost']),
            'discount' => Decimal::trim((string) $p['discount']),
            'version' => (int) $p['version'],
            'has_receipt' => $p['receipt_file'] !== null,
            'duplicates' => $duplicates,
            'request_order' => $this->requestOrderFor($id),
            'lines' => array_map(static function (array $l): array {
                $remaining = Decimal::sub((string) $l['qty_base'], (string) $l['qty_received_base'], 4);

                return [
                    'id' => (int) $l['id'],
                    'line_no' => (int) $l['line_no'],
                    'item_id' => (int) $l['item_id'],
                    'item_name' => $l['item_name'],
                    'base_unit' => $l['base_unit_code'],
                    'unit_ref' => $l['unit_ref'],
                    'unit_label' => $l['unit_label'],
                    'unit_factor' => Decimal::trim((string) $l['unit_factor']),
                    'qty' => Decimal::trim((string) $l['qty']),
                    'qty_base' => Decimal::trim((string) $l['qty_base']),
                    'unit_price' => Decimal::trim((string) $l['unit_price']),
                    'subtotal' => Decimal::trim((string) $l['subtotal']),
                    'qty_received_base' => Decimal::trim((string) $l['qty_received_base']),
                    'qty_remaining_base' => Decimal::trim($remaining),
                    'qty_remaining' => Decimal::trim(Decimal::div($remaining, (string) $l['unit_factor'], 4)),
                    'notes' => $l['notes'],
                ];
            }, $lines),
            'receivings' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'number' => $r['receiving_no'],
                'status' => $r['status'],
                'received_at' => $r['received_at'],
                'notes' => $r['notes'],
                'by' => $r['created_by_name'],
                'reversed_at' => $r['reversed_at'],
                'reversed_by' => $r['reversed_by_name'],
                'reverse_reason' => $r['reverse_reason'],
                'items' => $receivingItems[(int) $r['id']] ?? [],
            ], $receivings),
            'history' => array_map(static fn (array $l): array => [
                'from' => $l['from_status'],
                'to' => $l['to_status'],
                'to_label' => self::STATUS_LABELS[$l['to_status']] ?? $l['to_status'],
                'note' => $l['note'],
                'by' => $l['actor_name'],
                'at' => $l['created_at'],
            ], $logs),
            'can' => $this->abilities($p, $receivings !== [], array_filter($receivings, static fn (array $r): bool => $r['status'] === 'posted') !== []),
        ];
    }

    /** The plan this purchase came from (estimate vs actual), or null. */
    private function requestOrderFor(int $purchaseId): ?array
    {
        try {
            $ro = $this->db->one('SELECT id, ro_no, order_date, est_total, created_by_name FROM inventory_request_orders WHERE purchase_id = ?', [$purchaseId]);
        } catch (\PDOException) {
            return null; // schema not upgraded yet
        }
        if ($ro === null) {
            return null;
        }

        return [
            'id' => (int) $ro['id'],
            'number' => $ro['ro_no'],
            'order_date' => $ro['order_date'],
            'est_total' => Decimal::trim((string) $ro['est_total']),
            'by' => $ro['created_by_name'],
            'lines' => array_map(static fn (array $l): array => [
                'item_id' => (int) $l['item_id'],
                'item_name' => $l['item_name'],
                'qty' => Decimal::trim((string) $l['qty']),
                'qty_base' => Decimal::trim((string) $l['qty_base']),
                'unit_label' => $l['unit_label'],
                'base_unit' => $l['base_unit_code'],
                'est_price' => Decimal::trim((string) $l['est_price']),
                'subtotal' => Decimal::trim((string) $l['subtotal']),
            ], $this->db->all('SELECT * FROM inventory_request_order_items WHERE request_order_id = ? ORDER BY line_no', [(int) $ro['id']])),
        ];
    }

    /** @param array<string, mixed> $r */
    private function summaryRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'number' => $r['purchase_no'],
            'outlet_id' => (int) $r['outlet_id'],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'purchase_date' => $r['purchase_date'],
            'supplier_id' => $r['supplier_id'] === null ? null : (int) $r['supplier_id'],
            'supplier_name' => $r['supplier_name'],
            'store_name' => $r['store_name'],
            'seller' => $r['supplier_name'] ?? $r['store_name'] ?? '—',
            'invoice_no' => $r['invoice_no'],
            'status' => $r['status'],
            'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
            'total' => Decimal::trim((string) $r['total']),
            'line_count' => isset($r['line_count']) ? (int) $r['line_count'] : null,
            'duplicate_suspect' => (bool) $r['duplicate_suspect'],
            'created_by' => (int) $r['created_by'],
            'created_by_name' => $r['created_by_name'],
            'is_mine' => (int) $r['created_by'] === $this->actor->userId,
            'submitted_at' => $r['submitted_at'],
            'reviewed_by_name' => $r['reviewed_by_name'],
            'reviewed_at' => $r['reviewed_at'],
            'created_at' => $r['created_at'],
            'updated_at' => $r['updated_at'],
        ];
    }

    /** What the current user may do with this purchase (the API still enforces each action). */
    private function abilities(array $p, bool $hasReceivings, ?bool $hasPosted = null): array
    {
        // Lines cannot be rewritten once any receiving (even a reversed one) refers to them.
        $hasPosted ??= $hasReceivings;
        $mine = (int) $p['created_by'] === $this->actor->userId;
        $status = (string) $p['status'];
        $review = $this->actor->can('purchase.review');
        $receive = $this->actor->can('purchase.receive');

        return [
            'edit' => ($mine && in_array($status, ['draft', 'returned'], true))
                || ($review && in_array($status, ['submitted', 'approved'], true) && !$hasReceivings),
            'submit' => $mine && in_array($status, ['draft', 'returned'], true),
            'cancel' => ($mine && in_array($status, ['draft', 'returned'], true))
                || ($review && in_array($status, ['draft', 'returned', 'submitted', 'approved'], true) && !$hasPosted && ($status !== 'draft' || $mine)),
            'return' => $review && $status === 'submitted',
            'approve' => $review && $status === 'submitted',
            'reject' => $review && ($status === 'submitted' || ($status === 'approved' && !$hasPosted)),
            'receive' => $receive && in_array($status, ['submitted', 'approved', 'partially_received'], true),
            'close' => $receive && $status === 'partially_received',
            'reverse_receiving' => $receive && $hasPosted,
            'upload_receipt' => ($mine && in_array($status, ['draft', 'returned', 'submitted'], true)) || $review,
        ];
    }

    /** @return array<string, mixed> purchase row the actor may see */
    private function visible(int $id): array
    {
        $this->actor->require('purchase.create');
        $p = $this->db->one('SELECT * FROM inventory_purchases WHERE id = ?', [$id]);
        if ($p !== null) {
            Outlet::check($p['outlet_id'], 'Pembelian tidak ditemukan.');
        }
        if ($p === null || (!$this->actor->can('purchase.view_all') && (int) $p['created_by'] !== $this->actor->userId)) {
            throw ApiException::notFound('Pembelian tidak ditemukan.');
        }
        // Someone else's draft is private to its author.
        if ($p['status'] === 'draft' && (int) $p['created_by'] !== $this->actor->userId && !$this->actor->isOwner()) {
            throw ApiException::notFound('Pembelian tidak ditemukan.');
        }

        return $p;
    }

    // ================================================================ create / edit / submit

    /** @return array<string, mixed> */
    public function create(array $data): array
    {
        $this->actor->require('purchase.create', 'Anda tidak memiliki izin membuat pembelian.');
        $action = in_array($data['action'] ?? 'draft', ['draft', 'submit', 'receive'], true) ? (string) ($data['action'] ?? 'draft') : 'draft';
        $submit = $action !== 'draft';
        $receiveKey = null;
        if ($action === 'receive') {
            // "Simpan & masukkan ke stok": the purchase is saved and every line is received at once.
            $this->actor->require('purchase.receive', 'Hanya Admin yang dapat langsung memasukkan pembelian ke stok. Pilih "Kirim ke Admin".');
            $receiveKey = (string) ($data['idempotency_key'] ?? '');
            if (!Support::isUuidish($receiveKey)) {
                throw ApiException::validation(['idempotency_key' => 'Kunci permintaan tidak valid. Muat ulang halaman.']);
            }
            $done = $this->db->one('SELECT purchase_id FROM inventory_receivings WHERE idempotency_key = ?', [$receiveKey]);
            if ($done !== null) {
                return $this->get((int) $done['purchase_id']); // the same tap arrived twice
            }
        }
        // One key per opened form: a refresh, a retry or a double tap sends the same key and gets the same purchase back.
        $requestKey = isset($data['request_key']) && Support::isUuidish((string) $data['request_key']) ? (string) $data['request_key'] : null;
        $already = fn (): ?array => $requestKey === null ? null
            : $this->db->one('SELECT id FROM inventory_purchases WHERE created_by = ? AND request_key = ?', [$this->actor->userId, $requestKey]);
        if (($done = $already()) !== null) {
            return $this->get((int) $done['id']);
        }
        $roId = isset($data['request_order_id']) && $data['request_order_id'] !== null && $data['request_order_id'] !== ''
            ? (int) $data['request_order_id'] : null;
        Outlet::id(); // one outlet must be chosen
        $clean = $this->validate($data, $submit);

        try {
            $id = $this->db->transaction(fn (): int => $this->insertPurchase($clean, $submit, $roId, $receiveKey, (bool) ($data['confirm_duplicate'] ?? false), $requestKey));
        } catch (\PDOException $e) {
            $done = !Db::isDuplicateKey($e) ? null
                : ($already() !== null ? ['purchase_id' => $already()['id']]
                : ($receiveKey !== null ? $this->db->one('SELECT purchase_id FROM inventory_receivings WHERE idempotency_key = ?', [$receiveKey]) : null));
            if ($done === null) {
                throw $e;
            }
            $id = (int) $done['purchase_id'];
        } catch (ApiException $e) {
            // The same form sent twice at once: the second waited for the Request Order and found it taken by the first.
            if ($e->errorCode === 'request_order_closed' && ($done = $already()) !== null) {
                return $this->get((int) $done['id']);
            }
            throw $e;
        }

        return $this->get($id);
    }

    /** @param array<string, mixed> $clean */
    private function insertPurchase(array $clean, bool $submit, ?int $roId, ?string $receiveKey, bool $confirmDuplicate, ?string $requestKey = null): int
    {
        $ro = null;
        if ($roId !== null) {
            $ro = $this->db->one('SELECT * FROM inventory_request_orders WHERE id = ? FOR UPDATE', [$roId]);
            if ($ro === null || !Outlet::allows($ro['outlet_id']) || (!$this->actor->can('purchase.view_all') && (int) $ro['created_by'] !== $this->actor->userId)) {
                throw ApiException::notFound('Request Order tidak ditemukan.');
            }
            if ($ro['status'] !== 'open') {
                throw ApiException::conflict('Request Order ' . $ro['ro_no'] . ' sudah diproses atau dibatalkan.', 'request_order_closed');
            }
        }

        $number = Support::nextNumber($this->db, 'inventory_sequences', 'PB', 'PB');
        $id = $this->db->insert(
            'INSERT INTO inventory_purchases
               (outlet_id, purchase_no, purchase_date, supplier_id, supplier_name, store_name, invoice_no, status,
                subtotal, extra_cost, discount, total, notes, created_by, created_by_name, request_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'draft\', ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                Outlet::id(), $number, $clean['purchase_date'], $clean['supplier_id'], $clean['supplier_name'], $clean['store_name'],
                $clean['invoice_no'], $clean['subtotal'], $clean['extra_cost'], $clean['discount'], $clean['total'],
                $clean['notes'], $this->actor->userId, $this->actor->name, $requestKey,
            ]
        );
        $this->insertLines($id, $clean['lines']);
        $this->log($id, null, 'draft', $ro !== null ? 'Dari Request Order ' . $ro['ro_no'] : null);
        $this->audit->record('purchase.created', 'purchase', $id, $number, ['total' => $clean['total'], 'lines' => count($clean['lines'])] + ($ro !== null ? ['request_order' => $ro['ro_no']] : []));
        if ($ro !== null) {
            // The plan is done: it now points at the actual purchase. Stock is untouched by this.
            $this->db->run(
                "UPDATE inventory_request_orders SET status = 'purchased', purchase_id = ?, closed_at = UTC_TIMESTAMP(), closed_by_name = ?, version = version + 1 WHERE id = ?",
                [$id, $this->actor->name, (int) $ro['id']]
            );
            $this->audit->record('request_order.purchased', 'request_order', (int) $ro['id'], (string) $ro['ro_no'], [
                'purchase' => $number, 'estimate' => Decimal::trim((string) $ro['est_total']), 'actual' => Decimal::trim($clean['total']),
            ]);
        }
        if ($submit) {
            $this->doSubmit($id);
        }
        if ($receiveKey !== null && $this->lockPurchase($id)['status'] !== 'received') {
            $lines = $this->db->all('SELECT id FROM inventory_purchase_items WHERE purchase_id = ? ORDER BY id', [$id]);
            $this->doReceive($id, [
                'idempotency_key' => $receiveKey,
                'confirm_duplicate' => $confirmDuplicate,
                'notes' => 'Diterima langsung saat pembelian disimpan.',
                'lines' => array_map(static fn (array $l): array => ['purchase_item_id' => (int) $l['id'], 'receive_all' => true], $lines),
            ], false);
        }

        return $id;
    }

    /** A cancelled or rejected purchase gives its Request Order back, so the plan can be processed again. */
    private function reopenRequestOrder(int $purchaseId): void
    {
        $ro = $this->db->one('SELECT id, ro_no FROM inventory_request_orders WHERE purchase_id = ? FOR UPDATE', [$purchaseId]);
        if ($ro === null) {
            return;
        }
        $this->db->run(
            "UPDATE inventory_request_orders SET status = 'open', purchase_id = NULL, closed_at = NULL, closed_by_name = NULL, version = version + 1 WHERE id = ?",
            [(int) $ro['id']]
        );
        $this->audit->record('request_order.reopened', 'request_order', (int) $ro['id'], (string) $ro['ro_no'], ['purchase_id' => $purchaseId]);
    }

    /** @return array<string, mixed> */
    public function update(int $id, array $data): array
    {
        $this->visible($id);
        $clean = $this->validate($data, false);
        $version = (new Input($data))->int('version', false, 1);

        $this->db->transaction(function () use ($id, $clean, $version): void {
            $p = $this->lockPurchase($id);
            $hasReceivings = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_receivings WHERE purchase_id = ?', [$id]) > 0;
            if (!$this->abilities($p, $hasReceivings)['edit']) {
                throw ApiException::forbidden('Pembelian dengan status "' . self::STATUS_LABELS[$p['status']] . '" tidak dapat diubah oleh Anda.', 'purchase_locked');
            }
            if ($version !== null && $version !== (int) $p['version']) {
                throw ApiException::conflict('Pembelian ini baru saja diubah orang lain. Muat ulang halaman lalu ulangi perubahan.', 'stale_version');
            }
            if (in_array($p['status'], ['submitted', 'approved'], true) && $clean['lines'] === []) {
                throw ApiException::validation(['lines' => 'Minimal satu bahan.']);
            }
            $before = ['total' => Decimal::trim((string) $p['total']), 'lines' => (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_purchase_items WHERE purchase_id = ?', [$id])];

            $this->db->run(
                'UPDATE inventory_purchases SET purchase_date = ?, supplier_id = ?, supplier_name = ?, store_name = ?, invoice_no = ?,
                        subtotal = ?, extra_cost = ?, discount = ?, total = ?, notes = ?, version = version + 1
                 WHERE id = ?',
                [
                    $clean['purchase_date'], $clean['supplier_id'], $clean['supplier_name'], $clean['store_name'], $clean['invoice_no'],
                    $clean['subtotal'], $clean['extra_cost'], $clean['discount'], $clean['total'], $clean['notes'], $id,
                ]
            );
            $this->db->run('DELETE FROM inventory_purchase_items WHERE purchase_id = ?', [$id]);
            $this->insertLines($id, $clean['lines']);
            if ($p['status'] === 'submitted' && $clean['invoice_no'] !== null) {
                $dups = $this->findDuplicates($clean['supplier_id'], $clean['store_name'], $clean['invoice_no'], $clean['purchase_date'], $id, (int) $p['outlet_id']);
                $this->db->run('UPDATE inventory_purchases SET duplicate_suspect = ? WHERE id = ?', [$dups !== [] ? 1 : 0, $id]);
            }
            $this->audit->record('purchase.updated', 'purchase', $id, (string) $p['purchase_no'], [
                'status' => $p['status'],
                'by_reviewer' => (int) $p['created_by'] !== $this->actor->userId,
                'before' => $before,
                'after' => ['total' => Decimal::trim($clean['total']), 'lines' => count($clean['lines'])],
            ]);
        });

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function submit(int $id): array
    {
        $this->visible($id);
        $this->db->transaction(fn () => $this->doSubmit($id));

        return $this->get($id);
    }

    private function doSubmit(int $id): void
    {
        $p = $this->lockPurchase($id);
        if ((int) $p['created_by'] !== $this->actor->userId || !in_array($p['status'], ['draft', 'returned'], true)) {
            throw ApiException::forbidden('Pembelian ini tidak dapat dikirim.', 'purchase_locked');
        }
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM inventory_purchase_items WHERE purchase_id = ?', [$id]) === 0) {
            throw ApiException::validation(['lines' => 'Tambahkan minimal satu bahan sebelum mengirim ke Admin.']);
        }
        $dups = $p['invoice_no'] !== null
            ? $this->findDuplicates($p['supplier_id'] === null ? null : (int) $p['supplier_id'], $p['store_name'], (string) $p['invoice_no'], (string) $p['purchase_date'], $id, (int) $p['outlet_id'])
            : [];
        $this->db->run(
            "UPDATE inventory_purchases SET status = 'submitted', submitted_at = UTC_TIMESTAMP(), duplicate_suspect = ?, version = version + 1 WHERE id = ?",
            [$dups !== [] ? 1 : 0, $id]
        );
        $this->log($id, (string) $p['status'], 'submitted', $dups !== [] ? 'Nomor nota mirip/sama dengan ' . implode(', ', array_column($dups, 'number')) : null);
        $this->audit->record('purchase.submitted', 'purchase', $id, (string) $p['purchase_no'], ['duplicate_suspect' => $dups !== []]);

        if ((bool) (Settings::all($this->db)['auto_receive_on_submit'] ?? false) && $dups === []) {
            // Owner setting: goods are treated as received on submit (stock increases immediately).
            $lines = $this->db->all('SELECT id FROM inventory_purchase_items WHERE purchase_id = ?', [$id]);
            $this->doReceive($id, [
                'idempotency_key' => 'auto-' . $id . '-' . bin2hex(random_bytes(6)),
                'notes' => 'Diterima otomatis saat dikirim (pengaturan Owner).',
                'lines' => array_map(static fn (array $l): array => ['purchase_item_id' => (int) $l['id'], 'receive_all' => true], $lines),
            ], true);
        }
    }

    /**
     * @return array{purchase_date: string, supplier_id: ?int, supplier_name: ?string, store_name: ?string, invoice_no: ?string,
     *               notes: ?string, extra_cost: string, discount: string, subtotal: string, total: string, lines: list<array<string, mixed>>}
     */
    private function validate(array $data, bool $forSubmit): array
    {
        $in = new Input($data);
        $date = $in->date('purchase_date', true, 'Tanggal pembelian') ?? Support::today();
        if ($date > (new \DateTimeImmutable(Support::today()))->modify('+1 day')->format('Y-m-d')) {
            $in->error('purchase_date', 'Tanggal pembelian tidak boleh di masa depan.');
        }
        $seller = LineInput::seller($this->db, $in, true);
        $invoice = $in->str('invoice_no', 60, false, 'Nomor nota');
        $notes = $in->str('notes', 1000, false, 'Catatan');
        $extra = $in->dec('extra_cost', 2, false, '0', false, '9999999999999', 'Biaya tambahan') ?? '0.00';
        $discount = $in->dec('discount', 2, false, '0', false, '9999999999999', 'Diskon') ?? '0.00';
        $rawLines = $in->list('lines', $forSubmit, 100, 'Daftar bahan');
        $checked = LineInput::validate($this->db, $in, $rawLines, 'unit_price', true, 'Harga satuan');
        $subtotal = $checked['subtotal'];
        $lines = array_map(static function (array $l): array {
            $l['unit_price'] = $l['price'];
            unset($l['price']);

            return $l;
        }, $checked['lines']);
        $supplierId = $seller['supplier_id'];
        $supplierName = $seller['supplier_name'];
        $storeName = $seller['store_name'];

        $total = Decimal::sub(Decimal::add($subtotal, $extra, 2), $discount, 2);
        if (Decimal::isNegative($total)) {
            $in->error('discount', 'Diskon tidak boleh melebihi total pembelian.');
        }
        $in->done();

        return [
            'purchase_date' => $date,
            'supplier_id' => $supplierId,
            'supplier_name' => $supplierName,
            'store_name' => $storeName,
            'invoice_no' => $invoice,
            'notes' => $notes,
            'extra_cost' => $extra,
            'discount' => $discount,
            'subtotal' => $subtotal,
            'total' => $total,
            'lines' => $lines,
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    private function insertLines(int $purchaseId, array $lines): void
    {
        foreach ($lines as $i => $l) {
            $this->db->run(
                'INSERT INTO inventory_purchase_items
                   (purchase_id, line_no, item_id, item_name, base_unit_code, unit_label, unit_ref, unit_factor, qty, qty_base, unit_price, subtotal, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $purchaseId, $i + 1, $l['item_id'], $l['item_name'], $l['base_unit_code'], $l['unit_label'], $l['unit_ref'],
                    $l['unit_factor'], $l['qty'], $l['qty_base'], $l['unit_price'], $l['subtotal'], $l['notes'],
                ]
            );
        }
    }

    // ================================================================ review

    /** @return array<string, mixed> */
    public function transition(int $id, string $action, array $data): array
    {
        $this->visible($id);
        $in = new Input($data);
        $note = $in->str('note', 1000, in_array($action, ['return', 'reject', 'close'], true), 'Catatan');
        $confirmDuplicate = $in->bool('confirm_duplicate');
        $in->done();

        $this->db->transaction(function () use ($id, $action, $note, $confirmDuplicate): void {
            $p = $this->lockPurchase($id);
            $any = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_receivings WHERE purchase_id = ?', [$id]) > 0;
            $posted = (int) $this->db->scalar("SELECT COUNT(*) FROM inventory_receivings WHERE purchase_id = ? AND status = 'posted'", [$id]) > 0;
            $can = $this->abilities($p, $any, $posted);
            if (!($can[$action] ?? false)) {
                throw ApiException::forbidden('Tindakan ini tidak tersedia untuk pembelian berstatus "' . self::STATUS_LABELS[$p['status']] . '".', 'invalid_transition');
            }

            $to = match ($action) {
                'return' => 'returned',
                'approve' => 'approved',
                'reject' => 'rejected',
                'cancel' => 'cancelled',
                'close' => 'received',
            };
            if ($action === 'approve') {
                $this->guardDuplicate($p, $confirmDuplicate);
            }
            $isReview = in_array($action, ['return', 'approve', 'reject'], true);
            $this->db->run(
                'UPDATE inventory_purchases SET status = ?, review_note = COALESCE(?, review_note), version = version + 1'
                . ($isReview ? ', reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP()' : '')
                . ($action === 'close' ? ', closed_at = UTC_TIMESTAMP()' : '')
                . ($action === 'approve' && $confirmDuplicate ? ', duplicate_confirmed_by = ' . $this->actor->userId : '')
                . ' WHERE id = ?',
                $isReview ? [$to, $note, $this->actor->userId, $this->actor->name, $id] : [$to, $note, $id]
            );
            $this->log($id, (string) $p['status'], $to, $note);
            $this->audit->record('purchase.' . $action, 'purchase', $id, (string) $p['purchase_no'], ['from' => $p['status'], 'note' => $note]);
            if ($to === 'cancelled' || $to === 'rejected') {
                $this->reopenRequestOrder($id);
            }
        });

        return $this->get($id);
    }

    /** @param array<string, mixed> $p */
    private function guardDuplicate(array $p, bool $confirmed): void
    {
        if ((bool) $p['duplicate_suspect'] && !$confirmed && $p['duplicate_confirmed_by'] === null) {
            $dups = $this->findDuplicates($p['supplier_id'] === null ? null : (int) $p['supplier_id'], $p['store_name'], (string) $p['invoice_no'], (string) $p['purchase_date'], (int) $p['id'], (int) $p['outlet_id']);
            throw new ApiException(409, 'duplicate_invoice', 'Nomor nota ini sama dengan pembelian lain. Periksa dulu agar stok tidak tercatat dua kali, lalu konfirmasi.', ['duplicates' => $dups]);
        }
    }

    // ================================================================ receiving

    /** @return array<string, mixed> */
    public function receive(int $id, array $data): array
    {
        $this->visible($id);
        $this->actor->require('purchase.receive', 'Hanya Admin yang dapat mengonfirmasi penerimaan barang.');
        $key = (string) ($data['idempotency_key'] ?? '');
        if (!Support::isUuidish($key)) {
            throw ApiException::validation(['idempotency_key' => 'Kunci permintaan tidak valid. Muat ulang halaman.']);
        }
        if ($this->db->one('SELECT id FROM inventory_receivings WHERE idempotency_key = ?', [$key]) !== null) {
            return $this->get($id); // the same click arrived twice; it was already posted
        }

        try {
            $this->db->transaction(fn () => $this->doReceive($id, $data, false));
        } catch (\PDOException $e) {
            if (!Db::isDuplicateKey($e) || $this->db->one('SELECT id FROM inventory_receivings WHERE idempotency_key = ?', [$key]) === null) {
                throw $e;
            }
        }

        return $this->get($id);
    }

    private function doReceive(int $id, array $data, bool $automatic): void
    {
        $in = new Input($data);
        $notes = $in->str('notes', 1000, false, 'Catatan penerimaan');
        $confirmDuplicate = $in->bool('confirm_duplicate');
        $rawLines = $in->list('lines', true, 100, 'Barang diterima');
        $in->done();

        $p = $this->lockPurchase($id);
        if (!in_array($p['status'], ['submitted', 'approved', 'partially_received'], true)) {
            throw ApiException::conflict('Pembelian berstatus "' . self::STATUS_LABELS[$p['status']] . '" tidak dapat diterima.', 'invalid_transition');
        }
        if ($p['status'] === 'submitted' && !$automatic) {
            $this->guardDuplicate($p, $confirmDuplicate);
        }

        $purchaseItems = [];
        foreach ($this->db->all('SELECT * FROM inventory_purchase_items WHERE purchase_id = ? ORDER BY id FOR UPDATE', [$id]) as $row) {
            $purchaseItems[(int) $row['id']] = $row;
        }

        $receipt = [];
        $errors = [];
        foreach ($rawLines as $index => $raw) {
            $line = new Input(is_array($raw) ? $raw : []);
            $piId = $line->int('purchase_item_id', true, 1);
            $pi = $piId !== null ? ($purchaseItems[$piId] ?? null) : null;
            if ($pi === null) {
                $errors['lines.' . $index . '.qty'] = 'Baris tidak ditemukan di pembelian ini.';
                continue;
            }
            if (isset($receipt[$piId])) {
                $errors['lines.' . $index . '.qty'] = 'Baris dikirim dua kali.';
                continue;
            }
            $remaining = Decimal::sub((string) $pi['qty_base'], (string) $pi['qty_received_base'], 4);
            if ($line->bool('receive_all')) {
                $qtyBase = $remaining;
                $qty = Decimal::div($remaining, (string) $pi['unit_factor'], 4);
            } else {
                $qty = $line->dec('qty', 4, false, '0', false, '99999999999', 'Jumlah diterima') ?? '0.0000';
                $qtyBase = Decimal::mul($qty, (string) $pi['unit_factor'], 4);
            }
            $rejected = $line->dec('qty_rejected', 4, false, '0', false, '99999999999', 'Jumlah rusak/ditolak') ?? '0.0000';
            $condition = $line->str('condition_note', 255, false, 'Keterangan');
            if (!$line->ok()) {
                $errors['lines.' . $index . '.qty'] = 'Jumlah tidak valid.';
                continue;
            }
            if (Decimal::cmp($qtyBase, $remaining) > 0) {
                $errors['lines.' . $index . '.qty'] = sprintf(
                    'Melebihi sisa yang belum diterima (%s %s). Jika barang memang datang lebih banyak, ubah jumlah di pembelian terlebih dulu.',
                    Decimal::trim(Decimal::div($remaining, (string) $pi['unit_factor'], 4)),
                    $pi['unit_label']
                );
                continue;
            }
            if (Decimal::isZero($qtyBase) && Decimal::isZero($rejected)) {
                continue; // line not part of this delivery
            }
            $receipt[$piId] = ['pi' => $pi, 'qty' => $qty, 'qty_base' => $qtyBase, 'rejected' => $rejected, 'condition' => $condition];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        $anyStock = array_filter($receipt, static fn (array $r): bool => Decimal::isPositive($r['qty_base']));
        if ($anyStock === []) {
            throw ApiException::validation(['lines' => 'Isi jumlah barang yang benar-benar diterima (minimal satu bahan).']);
        }

        $number = Support::nextNumber($this->db, 'inventory_sequences', 'TR', 'TR');
        $receivingId = $this->db->insert(
            'INSERT INTO inventory_receivings (receiving_no, purchase_id, idempotency_key, received_at, notes, created_by, created_by_name)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, ?, ?)',
            [$number, $id, (string) $data['idempotency_key'], $notes, $this->actor->userId, $this->actor->name]
        );

        $ledger = new StockLedger($this->db, (int) $p['outlet_id']);
        $ledger->lock(array_map(static fn (array $r): int => (int) $r['pi']['item_id'], array_values($anyStock)));
        foreach ($receipt as $piId => $r) {
            $movementId = null;
            if (Decimal::isPositive($r['qty_base'])) {
                $movementId = $ledger->post([
                    'item_id' => (int) $r['pi']['item_id'],
                    'type' => 'purchase_in',
                    'qty_change' => $r['qty_base'],
                    'unit_cost' => Decimal::div((string) $r['pi']['unit_price'], (string) $r['pi']['unit_factor'], 4),
                    'source_type' => 'receiving',
                    'source_id' => $receivingId,
                    'source_ref' => $p['purchase_no'] . ' / ' . $number,
                    'ref_key' => 'receiving:' . $receivingId . ':pi:' . $piId,
                    'user_id' => $this->actor->userId,
                    'user_name' => $this->actor->name,
                ]);
                $this->db->run('UPDATE inventory_purchase_items SET qty_received_base = qty_received_base + ? WHERE id = ?', [$r['qty_base'], $piId]);
            }
            $this->db->insert(
                'INSERT INTO inventory_receiving_items (receiving_id, purchase_item_id, item_id, qty_received, qty_received_base, qty_rejected, condition_note, movement_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$receivingId, $piId, (int) $r['pi']['item_id'], $r['qty'], $r['qty_base'], $r['rejected'], $r['condition'], $movementId]
            );
        }

        $to = $this->receivedStatus($id);
        $wasReviewed = $p['reviewed_by'] !== null;
        $this->db->run(
            'UPDATE inventory_purchases SET status = ?, version = version + 1'
            . ($wasReviewed ? '' : ', reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP()')
            . ($p['status'] === 'submitted' && $confirmDuplicate ? ', duplicate_confirmed_by = ' . $this->actor->userId : '')
            . ($to === 'received' ? ', closed_at = UTC_TIMESTAMP()' : '')
            . ' WHERE id = ?',
            $wasReviewed ? [$to, $id] : [$to, $this->actor->userId, $this->actor->name, $id]
        );
        $this->log($id, (string) $p['status'], $to, trim('Penerimaan ' . $number . ($notes !== null ? ': ' . $notes : '')));
        $this->audit->record('purchase.received', 'purchase', $id, (string) $p['purchase_no'], [
            'receiving' => $number,
            'automatic' => $automatic,
            'lines' => array_map(static fn (array $r): array => ['item' => $r['pi']['item_name'], 'qty_base' => Decimal::trim($r['qty_base']), 'rejected' => Decimal::trim($r['rejected'])], array_values($receipt)),
        ]);
    }

    /** received when every line is fully received, else partially_received (or approved when nothing is left). */
    private function receivedStatus(int $purchaseId): string
    {
        $row = $this->db->one(
            'SELECT SUM(qty_received_base >= qty_base) AS complete, SUM(qty_received_base > 0) AS started, COUNT(*) AS total
             FROM inventory_purchase_items WHERE purchase_id = ?',
            [$purchaseId]
        );
        if ((int) $row['complete'] === (int) $row['total']) {
            return 'received';
        }

        return (int) $row['started'] > 0 ? 'partially_received' : 'approved';
    }

    /** Undo a posted receiving (wrong quantity, wrong item). Stock goes back out through the ledger. */
    public function reverseReceiving(int $receivingId, array $data): array
    {
        $this->actor->require('purchase.receive');
        $in = new Input($data);
        $reason = $in->str('reason', 255, true, 'Alasan pembatalan penerimaan');
        $in->done();

        $purchaseId = $this->db->transaction(function () use ($receivingId, $reason): int {
            $rec = $this->db->one('SELECT * FROM inventory_receivings WHERE id = ? FOR UPDATE', [$receivingId]);
            if ($rec === null) {
                throw ApiException::notFound('Penerimaan tidak ditemukan.');
            }
            if ($rec['status'] !== 'posted') {
                throw ApiException::conflict('Penerimaan ini sudah dibatalkan sebelumnya.', 'already_reversed');
            }
            $p = $this->lockPurchase((int) $rec['purchase_id']);
            Outlet::check($p['outlet_id'], 'Penerimaan tidak ditemukan.');
            $items = $this->db->all('SELECT * FROM inventory_receiving_items WHERE receiving_id = ? ORDER BY id', [$receivingId]);
            $this->db->all('SELECT id FROM inventory_purchase_items WHERE purchase_id = ? FOR UPDATE', [(int) $p['id']]);

            $ledger = new StockLedger($this->db, (int) $p['outlet_id']);
            $withStock = array_filter($items, static fn (array $i): bool => Decimal::isPositive((string) $i['qty_received_base']));
            $lockedRows = $ledger->lock(array_map(static fn (array $i): int => (int) $i['item_id'], array_values($withStock)));
            $shortages = [];
            foreach ($withStock as $i) {
                if (Decimal::cmp($ledger->onHand((int) $i['item_id']), (string) $i['qty_received_base']) < 0) {
                    $locked = $lockedRows[(int) $i['item_id']];
                    $shortages[] = ['item_id' => (int) $i['item_id'], 'name' => $locked['name'], 'unit' => $locked['unit_code'], 'available' => Decimal::trim($locked['on_hand']), 'required' => Decimal::trim((string) $i['qty_received_base'])];
                }
            }
            if ($shortages !== []) {
                throw new ApiException(409, 'insufficient_stock', 'Sebagian barang dari penerimaan ini sudah terpakai, jadi penerimaan tidak dapat dibatalkan seluruhnya. Gunakan Penyesuaian Stok untuk koreksi.', ['shortages' => $shortages]);
            }
            foreach ($withStock as $i) {
                $reversal = $ledger->post([
                    'item_id' => (int) $i['item_id'],
                    'type' => 'receipt_reversal',
                    'qty_change' => Decimal::negate((string) $i['qty_received_base']),
                    'source_type' => 'receiving_reversal',
                    'source_id' => $receivingId,
                    'source_ref' => $p['purchase_no'] . ' / ' . $rec['receiving_no'],
                    'ref_key' => 'receiving_reversal:' . $receivingId . ':pi:' . $i['purchase_item_id'],
                    'reverses' => $i['movement_id'] === null ? null : (int) $i['movement_id'],
                    'reason' => $reason,
                    'user_id' => $this->actor->userId,
                    'user_name' => $this->actor->name,
                ]);
                $this->db->run('UPDATE inventory_purchase_items SET qty_received_base = qty_received_base - ? WHERE id = ?', [(string) $i['qty_received_base'], (int) $i['purchase_item_id']]);
                $this->db->run('UPDATE inventory_receiving_items SET reversal_movement_id = ? WHERE id = ?', [$reversal, (int) $i['id']]);
            }
            $this->db->run(
                "UPDATE inventory_receivings SET status = 'reversed', reversed_at = UTC_TIMESTAMP(), reversed_by = ?, reversed_by_name = ?, reverse_reason = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $reason, $receivingId]
            );
            $to = $this->receivedStatus((int) $p['id']);
            $this->db->run('UPDATE inventory_purchases SET status = ?, closed_at = NULL, version = version + 1 WHERE id = ?', [$to, (int) $p['id']]);
            $this->log((int) $p['id'], (string) $p['status'], $to, 'Penerimaan ' . $rec['receiving_no'] . ' dibatalkan: ' . $reason);
            $this->audit->record('receiving.reversed', 'purchase', (int) $p['id'], (string) $p['purchase_no'], ['receiving' => $rec['receiving_no'], 'reason' => $reason]);

            return (int) $p['id'];
        });

        return $this->get($purchaseId);
    }

    // ================================================================ receipt photo

    public function uploadReceipt(int $id, ?array $file): array
    {
        $p = $this->visible($id);
        $hasReceivings = (int) $this->db->scalar('SELECT COUNT(*) FROM inventory_receivings WHERE purchase_id = ?', [$id]) > 0;
        if (!$this->abilities($p, $hasReceivings)['upload_receipt']) {
            throw ApiException::forbidden('Foto nota tidak dapat diubah untuk pembelian ini.', 'purchase_locked');
        }
        if ($file === null) {
            throw ApiException::validation(['file' => 'Pilih foto nota.']);
        }
        $name = Upload::storeImage($file, $this->uploadDir, self::MAX_RECEIPT_BYTES);
        $this->db->run('UPDATE inventory_purchases SET receipt_file = ? WHERE id = ?', [$name, $id]);
        if (Upload::isSafeName($p['receipt_file'])) {
            @unlink($this->uploadDir . '/' . $p['receipt_file']);
        }
        $this->audit->record('purchase.receipt_uploaded', 'purchase', $id, (string) $p['purchase_no']);

        return ['has_receipt' => true];
    }

    /** @return array{content: string, type: string} */
    public function receipt(int $id): array
    {
        $p = $this->visible($id);
        $name = $p['receipt_file'];
        if (!Upload::isSafeName($name) || !is_file($this->uploadDir . '/' . $name)) {
            throw ApiException::notFound('Foto nota belum diunggah.');
        }

        return ['content' => (string) file_get_contents($this->uploadDir . '/' . $name), 'type' => Upload::contentType((string) $name)];
    }

    // ================================================================ duplicates

    /** @return list<array<string, mixed>> */
    public function checkInvoice(?int $supplierId, ?string $storeName, ?string $invoice, ?string $date, ?int $excludeId): array
    {
        $this->actor->require('purchase.create');
        if ($invoice === null || ($supplierId === null && $storeName === null)) {
            return [];
        }

        return $this->findDuplicates($supplierId, $storeName, $invoice, $date ?? Support::today(), $excludeId, (int) Outlet::current()['id']);
    }

    /** @return list<array<string, mixed>> */
    private function findDuplicates(?int $supplierId, ?string $storeName, string $invoice, string $date, ?int $excludeId, int $outletId): array
    {
        $days = (int) (Settings::all($this->db)['duplicate_invoice_days'] ?? 90);
        $from = (new \DateTimeImmutable($date))->modify("-{$days} days")->format('Y-m-d');
        $to = (new \DateTimeImmutable($date))->modify("+{$days} days")->format('Y-m-d');
        $normalized = strtoupper((string) preg_replace('/[\s\-\/.]+/', '', $invoice));

        $rows = $this->db->all(
            "SELECT id, purchase_no, purchase_date, status, invoice_no, created_by_name FROM inventory_purchases
             WHERE outlet_id = {$outletId} AND invoice_no IS NOT NULL AND status NOT IN ('cancelled','rejected') AND id <> ?
               AND purchase_date BETWEEN ? AND ?
               AND " . ($supplierId !== null ? 'supplier_id = ?' : 'supplier_id IS NULL AND store_name = ?'),
            [$excludeId ?? 0, $from, $to, $supplierId ?? $storeName]
        );
        $out = [];
        foreach ($rows as $r) {
            if (strtoupper((string) preg_replace('/[\s\-\/.]+/', '', (string) $r['invoice_no'])) === $normalized) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'number' => $r['purchase_no'],
                    'date' => $r['purchase_date'],
                    'status' => $r['status'],
                    'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
                    'by' => $r['created_by_name'],
                ];
            }
        }

        return $out;
    }

    // ================================================================ helpers

    /** @return array<string, mixed> */
    private function lockPurchase(int $id): array
    {
        return $this->db->one('SELECT * FROM inventory_purchases WHERE id = ? FOR UPDATE', [$id])
            ?? throw ApiException::notFound('Pembelian tidak ditemukan.');
    }

    private function log(int $purchaseId, ?string $from, string $to, ?string $note): void
    {
        $this->db->run(
            'INSERT INTO inventory_purchase_status_logs (purchase_id, from_status, to_status, note, actor_id, actor_name) VALUES (?, ?, ?, ?, ?, ?)',
            [$purchaseId, $from, $to, $note === null ? null : mb_substr($note, 0, 1000), $this->actor->userId, $this->actor->name]
        );
    }
}
