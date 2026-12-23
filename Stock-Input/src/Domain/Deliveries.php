<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Audit;
use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Decimal;
use VanDamik\StockInput\Core\Input;
use VanDamik\StockInput\Core\Outlet;
use VanDamik\StockInput\Core\Support;

/**
 * "Barang datang": staff compare the goods that arrive with the order.
 *
 * An order is a purchase from Inventory that still has goods to receive, or an open Request Order
 * (a plan whose purchase has not been entered yet). Staff mark every line: sesuai / kurang / tidak
 * datang / rusak / lebih, add photos, and send the result. Sending NEVER changes stock.
 *
 * When the Admin approves, Inventory itself books the receiving (InventoryBridge). Goods that did not
 * arrive stay open on the order, so the next arrival shows up here again with what is still missing.
 * An order that only exists as a Request Order first needs its purchase (prices, invoice) in Inventory.
 */
final class Deliveries
{
    private const OPEN_PURCHASE = ['submitted', 'approved', 'partially_received'];
    public const RESULTS = ['ok' => 'Sesuai', 'short' => 'Kurang', 'missing' => 'Tidak datang', 'damaged' => 'Ada yang rusak', 'more' => 'Lebih'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly array $settings,
        private readonly array $dbConfig,
        private readonly string $ip = '',
        private readonly string $userAgent = '',
    ) {
    }

    // ------------------------------------------------------------------ orders waiting for goods

    /** Every order that still expects goods, with the check that is going on (if any). */
    public function orders(): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin mengecek barang datang.');
        $open = [];
        foreach ($this->db->all('SELECT * FROM stockin_deliveries WHERE open_key IS NOT NULL AND ' . Outlet::sql()) as $d) {
            $open[(string) $d['open_key']] = $d;
        }
        $orders = [];
        $in = "'" . implode("','", self::OPEN_PURCHASE) . "'";
        foreach ($this->db->all(
            "SELECT p.id, p.purchase_no, p.purchase_date, p.supplier_name, p.store_name, p.status, r.id AS ro_id
             FROM inventory_purchases p LEFT JOIN inventory_request_orders r ON r.purchase_id = p.id
             WHERE " . Outlet::sql('p.outlet_id') . " AND p.status IN ($in) ORDER BY p.purchase_date DESC, p.id DESC LIMIT 200"
        ) as $p) {
            $d = $open['purchase:' . $p['id']] ?? ($p['ro_id'] !== null ? ($open['request_order:' . $p['ro_id']] ?? null) : null);
            $orders[] = $this->orderRow('purchase', (int) $p['id'], (string) $p['purchase_no'], (string) $p['purchase_date'], $p['supplier_name'] ?? $p['store_name'], $p['status'] === 'partially_received', $d);
            if ($d !== null) {
                unset($open[(string) $d['open_key']]);
            }
        }
        foreach ($this->db->all("SELECT id, ro_no, order_date, supplier_name, store_name FROM inventory_request_orders WHERE " . Outlet::sql() . " AND status = 'open' ORDER BY order_date DESC, id DESC LIMIT 200") as $r) {
            $d = $open['request_order:' . $r['id']] ?? null;
            $orders[] = $this->orderRow('request_order', (int) $r['id'], (string) $r['ro_no'], (string) $r['order_date'], $r['supplier_name'] ?? $r['store_name'], false, $d);
            unset($open['request_order:' . $r['id']]);
        }
        // Checks whose order was closed in Inventory meanwhile: still shown, so they can be finished or cancelled.
        foreach ($open as $d) {
            $orders[] = $this->orderRow((string) $d['source_type'], (int) $d['source_id'], (string) $d['source_no'], (string) $d['business_date'], $d['supplier_name'], false, $d);
        }
        $lines = $this->orderLineSummary($orders);
        foreach ($orders as &$o) {
            $o += $lines[$o['source_type'] . ':' . $o['source_id']] ?? ['items' => [], 'item_count' => 0];
        }
        unset($o);

        return ['items' => array_values(array_filter($orders, static fn (array $o): bool => $o['item_count'] > 0 || $o['delivery_id'] !== null))];
    }

    private function orderRow(string $type, int $id, string $no, string $date, ?string $supplier, bool $partial, ?array $d): array
    {
        return [
            'source_type' => $type, 'source_id' => $id, 'number' => $no, 'date' => $date, 'supplier' => $supplier, 'partial' => $partial,
            'delivery_id' => $d !== null ? (int) $d['id'] : null,
            'state' => $d === null ? 'waiting' : (string) $d['status'],
            'checked_by_name' => $d['submitted_by_name'] ?? $d['created_by_name'] ?? null,
        ];
    }

    /** @return array<string, array{items: list<string>, item_count: int}> names only: staff never see prices here */
    private function orderLineSummary(array $orders): array
    {
        $out = [];
        $ids = ['purchase' => [], 'request_order' => []];
        foreach ($orders as $o) {
            $ids[$o['source_type']][] = (int) $o['source_id'];
        }
        $queries = [
            'purchase' => 'SELECT purchase_id AS oid, item_name FROM inventory_purchase_items WHERE qty_received_base < qty_base AND purchase_id IN (%s) ORDER BY line_no',
            'request_order' => 'SELECT request_order_id AS oid, item_name FROM inventory_request_order_items WHERE request_order_id IN (%s) ORDER BY line_no',
        ];
        foreach ($queries as $type => $sql) {
            if ($ids[$type] === []) {
                continue;
            }
            foreach ($this->db->all(sprintf($sql, implode(',', $ids[$type]))) as $l) {
                $k = $type . ':' . $l['oid'];
                $out[$k] ??= ['items' => [], 'item_count' => 0];
                $out[$k]['item_count']++;
                if (count($out[$k]['items']) < 4) {
                    $out[$k]['items'][] = (string) $l['item_name'];
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ staff: checking

    /** Opens the check of one order (or continues the one that is already going on). */
    public function start(array $data): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin mengecek barang datang.');
        $in = new Input($data);
        $type = $in->enum('source_type', ['purchase', 'request_order'], null, 'Pesanan');
        $sourceId = $in->int('source_id', true, 1, 2147483647, 'Pesanan');
        $in->done();

        $order = $this->loadOrder((string) $type, (int) $sourceId);
        if ($order !== null) {
            Outlet::check($order['outlet_id'], 'Pesanan tidak ditemukan.');
        }
        $existing = $this->openFor((string) $type, (int) $sourceId);
        if ($existing !== null) {
            return $this->get((int) $existing['id']);
        }
        if ($order === null || !$order['open']) {
            throw ApiException::conflict('Pesanan ini sudah selesai atau dibatalkan.', 'order_closed');
        }
        if ($order['lines'] === []) {
            throw ApiException::conflict('Semua barang di pesanan ini sudah diterima.', 'nothing_to_receive');
        }
        try {
            $id = $this->db->transaction(function () use ($type, $sourceId, $order): int {
                $number = Support::nextNumber($this->db, 'stockin_sequences', 'DLV', 'BD');
                $id = $this->db->insert(
                    'INSERT INTO stockin_deliveries (outlet_id, delivery_no, source_type, source_id, source_no, supplier_name, business_date, open_key, created_by, created_by_name)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$order['outlet_id'], $number, $type, $sourceId, $order['number'], $order['supplier'], Support::today(), $type . ':' . $sourceId, $this->actor->userId, $this->actor->name]
                );
                foreach ($order['lines'] as $i => $l) {
                    $this->db->run(
                        'INSERT INTO stockin_delivery_lines (delivery_id, inventory_item_id, item_name, unit_label, unit_factor, sort_order, ordered_qty) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$id, $l['item_id'], $l['name'], $l['unit'], $l['factor'], $i, $l['qty']]
                    );
                }
                $this->audit->record('delivery.started', 'delivery', $id, $number, ['order' => $order['number'], 'lines' => count($order['lines'])]);

                return $id;
            });
        } catch (\PDOException $e) {
            // Someone else opened it a moment earlier: continue theirs.
            $existing = Db::isDuplicateKey($e) ? $this->openFor((string) $type, (int) $sourceId) : null;
            if ($existing === null) {
                throw $e;
            }
            $id = (int) $existing['id'];
        }

        return $this->get($id);
    }

    public function saveLine(int $id, int $lineId, array $data): array
    {
        $in = new Input($data);
        $result = (string) $in->enum('result', array_keys(self::RESULTS), null, 'Hasil cek');
        $received = $in->dec('received_qty', 4, false, '0', false, '99999999999', 'Jumlah yang datang');
        $rejected = $in->dec('rejected_qty', 4, false, '0', false, '99999999999', 'Jumlah yang rusak') ?? '0.0000';
        $note = $in->str('note', 255, false, 'Catatan');
        $in->done();

        $this->db->transaction(function () use ($id, $lineId, $result, $received, $rejected, $note): void {
            $this->editable($id);
            $l = $this->db->one('SELECT * FROM stockin_delivery_lines WHERE id = ? AND delivery_id = ? FOR UPDATE', [$lineId, $id])
                ?? throw ApiException::notFound('Barang ini tidak ada di pesanan.');
            $ordered = (string) $l['ordered_qty'];
            $errors = [];
            if ($result === 'ok' || $result === 'missing') {
                $received = $result === 'ok' ? $ordered : '0.0000';
                $rejected = '0.0000';
            } elseif ($received === null) {
                $errors['received_qty'] = 'Isi jumlah barang yang datang.';
            } elseif ($result === 'short') {
                $rejected = '0.0000';
                if (Decimal::cmp($received, $ordered) >= 0) {
                    $errors['received_qty'] = 'Jumlahnya tidak kurang dari pesanan. Pilih "Sesuai" atau "Lebih".';
                } elseif (Decimal::isZero($received)) {
                    $errors['received_qty'] = 'Kalau tidak ada yang datang, pilih "Tidak datang".';
                }
            } elseif ($result === 'more') {
                $rejected = '0.0000';
                if (Decimal::cmp($received, $ordered) <= 0) {
                    $errors['received_qty'] = 'Jumlahnya tidak lebih dari pesanan.';
                }
            } elseif (!Decimal::isPositive($rejected)) {
                $errors['rejected_qty'] = 'Isi berapa yang rusak.';
            }
            if ($errors !== []) {
                throw ApiException::validation($errors);
            }
            $this->db->run(
                'UPDATE stockin_delivery_lines SET result = ?, received_qty = ?, rejected_qty = ?, note = ?, checked_by = ?, checked_by_name = ?, checked_at = UTC_TIMESTAMP() WHERE id = ?',
                [$result, $received, $rejected, $note, $this->actor->userId, $this->actor->name, $lineId]
            );
        });

        return $this->get($id);
    }

    /** "Semua sesuai": marks every line that was not checked yet as complete. */
    public function allOk(int $id): array
    {
        $this->db->transaction(function () use ($id): void {
            $this->editable($id);
            $this->db->run(
                "UPDATE stockin_delivery_lines SET result = 'ok', received_qty = ordered_qty, rejected_qty = 0, checked_by = ?, checked_by_name = ?, checked_at = UTC_TIMESTAMP()
                 WHERE delivery_id = ? AND result = 'pending'",
                [$this->actor->userId, $this->actor->name, $id]
            );
        });

        return $this->get($id);
    }

    /** Photo of the whole delivery / the invoice (lineId null) or of one item. */
    public function addPhoto(int $id, ?int $lineId, Photos $photos, ?array $file, ?bool $live, ?string $key = null): array
    {
        $this->editable($id);
        if ($lineId !== null && (int) $this->db->scalar('SELECT COUNT(*) FROM stockin_delivery_lines WHERE id = ? AND delivery_id = ?', [$lineId, $id]) === 0) {
            throw ApiException::notFound('Barang ini tidak ada di pesanan.');
        }
        [$type, $owner] = $lineId !== null ? ['delivery_line', $lineId] : ['delivery', $id];
        $photo = $photos->add($file, $type, $owner, $live, $key, fn (): array => $this->editable($id));

        return $key !== null ? ['photo' => $photo, 'line_id' => $lineId] : $this->get($id);
    }

    public function removePhoto(int $id, int $photoId, Photos $photos): array
    {
        $this->editable($id);
        $p = $this->db->one(
            "SELECT * FROM stockin_photos WHERE id = ? AND deleted_at IS NULL AND ((owner_type = 'delivery' AND owner_id = ?)
               OR (owner_type = 'delivery_line' AND owner_id IN (SELECT id FROM stockin_delivery_lines WHERE delivery_id = ?)))",
            [$photoId, $id, $id]
        ) ?? throw ApiException::notFound('Foto tidak ditemukan.');
        if ((int) $p['uploaded_by'] !== $this->actor->userId && !$this->actor->can('stock.review')) {
            throw ApiException::forbidden('Hanya yang mengambil foto ini yang bisa menghapusnya.', 'permission_denied');
        }
        $photos->softDelete($photoId);

        return $this->get($id);
    }

    public function submit(int $id, array $data): array
    {
        $in = new Input($data);
        $note = $in->str('note', 1000, false, 'Catatan');
        $extra = $in->str('extra_items', 500, false, 'Barang lain');
        $in->done();
        $this->db->transaction(function () use ($id, $note, $extra): void {
            $d = $this->editable($id);
            $lines = $this->db->all('SELECT * FROM stockin_delivery_lines WHERE delivery_id = ? ORDER BY sort_order, id', [$id]);
            $photos = Photos::forOwners($this->db, 'delivery_line', array_map(static fn (array $l): int => (int) $l['id'], $lines));
            $missing = [];
            foreach ($lines as $l) {
                if ($l['result'] === 'pending') {
                    $missing[] = ['line_id' => (int) $l['id'], 'title' => (string) $l['item_name'], 'reason' => 'belum dicek'];
                } elseif ($l['result'] === 'damaged' && $this->settings['problem_photo_required'] && ($photos[(int) $l['id']] ?? []) === []) {
                    $missing[] = ['line_id' => (int) $l['id'], 'title' => (string) $l['item_name'], 'reason' => 'belum ada foto barang rusak'];
                }
            }
            $arrived = array_filter($lines, static fn (array $l): bool => $l['result'] !== 'pending' && $l['result'] !== 'missing');
            if ($this->settings['delivery_photo_required'] && $arrived !== [] && (Photos::forOwners($this->db, 'delivery', [$id])[$id] ?? []) === []) {
                $missing[] = ['line_id' => null, 'title' => 'Foto barang atau nota', 'reason' => 'belum ada foto'];
            }
            if ($missing !== []) {
                throw new ApiException(422, 'report_incomplete', 'Belum lengkap: ' . count($missing) . ' hal belum selesai.', ['missing' => $missing]);
            }
            $again = $d['status'] === 'rejected';
            $this->db->run(
                "UPDATE stockin_deliveries SET status = 'submitted', submitted_by = ?, submitted_by_name = ?, submitted_at = UTC_TIMESTAMP(), note = ?, extra_items = ?, round = round + ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $extra, $again ? 1 : 0, $id]
            );
            $this->audit->record($again ? 'delivery.resubmitted' : 'delivery.submitted', 'delivery', $id, (string) $d['delivery_no'], [
                'order' => $d['source_no'], 'problems' => count(array_filter($lines, static fn (array $l): bool => $l['result'] !== 'ok')),
            ]);
        });

        return $this->get($id);
    }

    /** Stops a check that was opened by mistake or whose order no longer exists. */
    public function cancel(int $id): array
    {
        $this->db->transaction(function () use ($id): void {
            $d = $this->lock($id);
            if (in_array($d['status'], ['approved', 'cancelled'], true)) {
                throw ApiException::conflict('Pengecekan ini sudah selesai.', 'invalid_transition');
            }
            $reviewer = $this->actor->can('stock.review');
            if (!$reviewer && ($d['status'] === 'submitted' || (int) $d['created_by'] !== $this->actor->userId)) {
                throw ApiException::forbidden('Hanya yang memulai pengecekan ini atau Admin yang bisa membatalkannya.', 'permission_denied');
            }
            $this->db->run("UPDATE stockin_deliveries SET status = 'cancelled', open_key = NULL WHERE id = ?", [$id]);
            $this->audit->record('delivery.cancelled', 'delivery', $id, (string) $d['delivery_no'], ['order' => $d['source_no']]);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ admin: review

    public function approve(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Hanya Owner/Admin yang dapat menyetujui barang datang.');
        $in = new Input($data);
        $note = $in->str('note', 1000, false, 'Catatan');
        $confirmDuplicate = $in->bool('confirm_duplicate');
        $in->done();

        $this->db->transaction(function () use ($id, $note, $confirmDuplicate): void {
            $d = $this->lock($id);
            if ($d['status'] !== 'submitted') {
                throw ApiException::conflict('Pengecekan ini tidak sedang menunggu persetujuan.', 'invalid_transition');
            }
            $lines = $this->db->all('SELECT * FROM stockin_delivery_lines WHERE delivery_id = ? ORDER BY sort_order, id', [$id]);
            $arrived = array_filter($lines, static fn (array $l): bool => Decimal::isPositive((string) $l['received_qty']));
            $purchase = $this->purchaseOf($d);
            $result = 'none';
            $posted = [];
            $key = 'stockin-delivery-' . $id;
            $receiving = $this->db->one('SELECT id, receiving_no FROM inventory_receivings WHERE idempotency_key = ?', [$key]);
            if ($receiving !== null) {
                $result = 'received'; // Booked before, but the answer never reached this app.
            } elseif ($arrived !== []) {
                if ($purchase === null) {
                    throw new ApiException(409, 'purchase_needed', 'Pembelian untuk pesanan ini belum dibuat. Buat dulu di Inventory (isi harga dan nota), lalu setujui di sini.', ['request_order_id' => (int) $d['source_id']]);
                }
                if ($purchase['status'] === 'received') {
                    $result = 'already';
                } elseif (!in_array($purchase['status'], self::OPEN_PURCHASE, true)) {
                    throw ApiException::conflict(in_array($purchase['status'], ['cancelled', 'rejected'], true)
                        ? 'Pembelian ' . $purchase['purchase_no'] . ' sudah dibatalkan di Inventory. Batalkan pengecekan ini.'
                        : 'Pembelian ' . $purchase['purchase_no'] . ' belum dikirim di Inventory. Selesaikan dulu di sana, lalu setujui di sini.', 'order_closed');
                } else {
                    [$send, $posted] = $this->receivingLines($lines, (int) $purchase['id']);
                    if ($send === []) {
                        throw ApiException::conflict('Barang yang datang tidak ada di pembelian ' . $purchase['purchase_no'] . ' atau sudah diterima semua. Periksa pembeliannya di Inventory.', 'nothing_to_receive');
                    }
                    $receiving = InventoryBridge::receive(
                        $this->actor, (int) $d['outlet_id'], $this->dbConfig, (int) $purchase['id'], $key, $send,
                        mb_substr('Dicek ' . $d['submitted_by_name'] . ' di Stock Input (' . $d['delivery_no'] . ')' . ($d['note'] ? ': ' . $d['note'] : ''), 0, 1000),
                        $confirmDuplicate, $this->ip, $this->userAgent
                    );
                    $result = 'received';
                }
            }
            foreach ($posted as $lineId => $qty) {
                $this->db->run('UPDATE stockin_delivery_lines SET posted_qty = ? WHERE id = ?', [$qty, $lineId]);
            }
            $this->db->run(
                "UPDATE stockin_deliveries SET status = 'approved', open_key = NULL, reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ?,
                        stock_result = ?, purchase_id = ?, receiving_id = ?, receiving_no = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $result, $purchase['id'] ?? null, $receiving['id'] ?? null, $receiving['receiving_no'] ?? null, $id]
            );
            $this->audit->record('delivery.approved', 'delivery', $id, (string) $d['delivery_no'], [
                'order' => $d['source_no'], 'stock' => $result, 'receiving' => $receiving['receiving_no'] ?? null, 'note' => $note,
            ]);
        });

        return $this->get($id);
    }

    public function reject(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Hanya Owner/Admin yang dapat meminta cek ulang.');
        $in = new Input($data);
        $note = $in->str('note', 1000, true, 'Apa yang perlu dicek ulang');
        $in->done();
        $this->db->transaction(function () use ($id, $note): void {
            $d = $this->lock($id);
            if ($d['status'] !== 'submitted') {
                throw ApiException::conflict('Pengecekan ini tidak sedang menunggu persetujuan.', 'invalid_transition');
            }
            $this->db->run(
                "UPDATE stockin_deliveries SET status = 'rejected', reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $id]
            );
            $this->audit->record('delivery.rejected', 'delivery', $id, (string) $d['delivery_no'], ['note' => $note]);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ reading

    public function list(?string $status, ?string $from, ?string $to, int $limit, int $offset, int $page): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat barang datang.');
        $where = [Outlet::sql('d.outlet_id')];
        $params = [];
        if (in_array($status, ['draft', 'submitted', 'approved', 'rejected', 'cancelled'], true)) {
            $where[] = 'd.status = ?';
            $params[] = $status;
        }
        if ($from !== null && $to !== null) {
            $where[] = 'd.business_date BETWEEN ? AND ?';
            array_push($params, $from, $to);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_deliveries d $sql", $params);
        $rows = $this->db->all(
            "SELECT d.*, (SELECT COUNT(*) FROM stockin_delivery_lines l WHERE l.delivery_id = d.id) AS n_lines,
                    (SELECT COUNT(*) FROM stockin_delivery_lines l WHERE l.delivery_id = d.id AND l.result NOT IN ('ok','pending')) AS n_problems
             FROM stockin_deliveries d $sql ORDER BY d.id DESC LIMIT $limit OFFSET $offset",
            $params
        );

        return ['items' => array_map(static fn (array $d): array => self::head($d) + ['lines' => (int) $d['n_lines'], 'problems' => (int) $d['n_problems']], $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    public function get(int $id): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat barang datang.');
        $d = $this->db->one('SELECT * FROM stockin_deliveries WHERE id = ?', [$id]) ?? throw ApiException::notFound('Pengecekan barang tidak ditemukan.');
        Outlet::check($d['outlet_id'], 'Pengecekan barang tidak ditemukan.');
        $rows = $this->db->all('SELECT * FROM stockin_delivery_lines WHERE delivery_id = ? ORDER BY sort_order, id', [$id]);
        $photos = Photos::forOwners($this->db, 'delivery_line', array_map(static fn (array $l): int => (int) $l['id'], $rows));
        $lines = array_map(static fn (array $l): array => [
            'id' => (int) $l['id'], 'item_id' => (int) $l['inventory_item_id'], 'name' => $l['item_name'], 'unit' => $l['unit_label'],
            'ordered_qty' => (string) $l['ordered_qty'], 'result' => $l['result'], 'result_label' => self::RESULTS[$l['result']] ?? 'Belum dicek',
            'received_qty' => $l['received_qty'] !== null ? (string) $l['received_qty'] : null, 'rejected_qty' => (string) $l['rejected_qty'],
            'short_qty' => $l['received_qty'] !== null && Decimal::cmp((string) $l['received_qty'], (string) $l['ordered_qty']) < 0
                ? Decimal::sub((string) $l['ordered_qty'], (string) $l['received_qty'], 4) : null,
            'posted_qty' => $l['posted_qty'] !== null ? (string) $l['posted_qty'] : null,
            'note' => $l['note'], 'checked_by_name' => $l['checked_by_name'], 'photos' => $photos[(int) $l['id']] ?? [],
        ], $rows);
        $active = in_array($d['status'], ['draft', 'rejected'], true);
        $review = $this->actor->can('stock.review');
        $purchase = $review ? $this->purchaseOf($d) : null;

        return self::head($d) + [
            'lines' => $lines,
            'photos' => Photos::forOwners($this->db, 'delivery', [$id])[$id] ?? [],
            'progress' => ['done' => count(array_filter($lines, static fn (array $l): bool => $l['result'] !== 'pending')), 'total' => count($lines)],
            'rules' => ['photo' => (bool) $this->settings['delivery_photo_required'], 'problem_photo' => (bool) $this->settings['problem_photo_required']],
            'purchase' => $purchase !== null ? ['id' => (int) $purchase['id'], 'number' => $purchase['purchase_no'], 'status' => $purchase['status']] : null,
            'can' => [
                'edit' => $active,
                'cancel' => ($active && ($review || (int) $d['created_by'] === $this->actor->userId)) || ($review && $d['status'] === 'submitted'),
                'review' => $review && $d['status'] === 'submitted',
            ],
        ];
    }

    private static function head(array $d): array
    {
        return [
            'id' => (int) $d['id'], 'outlet_name' => Outlet::isAll() ? Outlet::name($d['outlet_id']) : null, 'number' => $d['delivery_no'], 'source_type' => $d['source_type'], 'source_id' => (int) $d['source_id'], 'source_no' => $d['source_no'],
            'supplier' => $d['supplier_name'], 'date' => $d['business_date'], 'status' => $d['status'], 'note' => $d['note'], 'extra_items' => $d['extra_items'],
            'created_by_name' => $d['created_by_name'], 'submitted_by_name' => $d['submitted_by_name'], 'submitted_at' => $d['submitted_at'],
            'reviewed_by_name' => $d['reviewed_by_name'], 'reviewed_at' => $d['reviewed_at'], 'review_note' => $d['review_note'],
            'stock_result' => $d['stock_result'], 'receiving_no' => $d['receiving_no'],
        ];
    }

    // ------------------------------------------------------------------ internals

    private function openFor(string $type, int $sourceId): ?array
    {
        $keys = [$type . ':' . $sourceId];
        if ($type === 'purchase') {
            $ro = $this->db->scalar('SELECT id FROM inventory_request_orders WHERE purchase_id = ?', [$sourceId]);
            if ($ro !== null && $ro !== false) {
                $keys[] = 'request_order:' . $ro; // checked while it was still a plan
            }
        }
        foreach ($keys as $k) {
            $d = $this->db->one('SELECT * FROM stockin_deliveries WHERE open_key = ?', [$k]);
            if ($d !== null) {
                return $d;
            }
        }

        return null;
    }

    /** @return array{outlet_id: int, number: string, supplier: ?string, open: bool, lines: list<array{item_id: int, name: string, unit: string, factor: string, qty: string}>}|null */
    private function loadOrder(string $type, int $id): ?array
    {
        if ($type === 'purchase') {
            $p = $this->db->one('SELECT outlet_id, purchase_no, supplier_name, store_name, status FROM inventory_purchases WHERE id = ?', [$id]);
            if ($p === null) {
                return null;
            }
            $rows = $this->db->all('SELECT item_id, item_name, unit_label, unit_factor, qty_base - qty_received_base AS rest FROM inventory_purchase_items WHERE purchase_id = ? AND qty_received_base < qty_base ORDER BY line_no', [$id]);

            return [
                'outlet_id' => (int) $p['outlet_id'], 'number' => (string) $p['purchase_no'], 'supplier' => $p['supplier_name'] ?? $p['store_name'], 'open' => in_array($p['status'], self::OPEN_PURCHASE, true),
                'lines' => array_map(static fn (array $l): array => [
                    'item_id' => (int) $l['item_id'], 'name' => (string) $l['item_name'], 'unit' => (string) $l['unit_label'], 'factor' => (string) $l['unit_factor'],
                    'qty' => Decimal::div((string) $l['rest'], (string) $l['unit_factor'], 4),
                ], $rows),
            ];
        }
        $r = $this->db->one('SELECT outlet_id, ro_no, supplier_name, store_name, status FROM inventory_request_orders WHERE id = ?', [$id]);
        if ($r === null) {
            return null;
        }
        $rows = $this->db->all('SELECT item_id, item_name, unit_label, unit_factor, qty FROM inventory_request_order_items WHERE request_order_id = ? ORDER BY line_no', [$id]);

        return [
            'outlet_id' => (int) $r['outlet_id'], 'number' => (string) $r['ro_no'], 'supplier' => $r['supplier_name'] ?? $r['store_name'], 'open' => $r['status'] === 'open',
            'lines' => array_map(static fn (array $l): array => [
                'item_id' => (int) $l['item_id'], 'name' => (string) $l['item_name'], 'unit' => (string) $l['unit_label'], 'factor' => (string) $l['unit_factor'], 'qty' => (string) $l['qty'],
            ], $rows),
        ];
    }

    /** The Inventory purchase this check belongs to; null = only a Request Order so far. */
    private function purchaseOf(array $d): ?array
    {
        if ($d['purchase_id'] !== null || $d['source_type'] === 'purchase') {
            return $this->db->one('SELECT id, purchase_no, status FROM inventory_purchases WHERE id = ?', [(int) ($d['purchase_id'] ?? $d['source_id'])]);
        }

        return $this->db->one('SELECT p.id, p.purchase_no, p.status FROM inventory_request_orders r JOIN inventory_purchases p ON p.id = r.purchase_id WHERE r.id = ?', [(int) $d['source_id']]);
    }

    /**
     * Matches the checked lines with the purchase (one row per item) in the purchase's own unit.
     * More than ordered is never booked: the order has to be changed in Inventory first.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<int, string>} lines for Inventory, and line id => booked quantity
     */
    private function receivingLines(array $lines, int $purchaseId): array
    {
        $items = [];
        foreach ($this->db->all('SELECT id, item_id, unit_factor, qty_base - qty_received_base AS rest FROM inventory_purchase_items WHERE purchase_id = ?', [$purchaseId]) as $pi) {
            $items[(int) $pi['item_id']] = $pi;
        }
        $send = [];
        $posted = [];
        $any = false;
        foreach ($lines as $l) {
            $pi = $items[(int) $l['inventory_item_id']] ?? null;
            $posted[(int) $l['id']] = '0.0000';
            $received = (string) $l['received_qty'];
            $rejected = (string) $l['rejected_qty'];
            if ($pi === null || (!Decimal::isPositive($received) && !Decimal::isPositive($rejected))) {
                continue;
            }
            $sameUnit = Decimal::cmp((string) $l['unit_factor'], (string) $pi['unit_factor']) === 0;
            $convert = static fn (string $qty): string => $sameUnit
                ? Decimal::round($qty, 4)
                : Decimal::div(Decimal::mul($qty, (string) $l['unit_factor'], 4), (string) $pi['unit_factor'], 4);
            $qty = $convert($received);
            $rest = Decimal::div((string) $pi['rest'], (string) $pi['unit_factor'], 4);
            $row = [
                'purchase_item_id' => (int) $pi['id'],
                'qty_rejected' => $convert($rejected),
                'condition_note' => mb_substr((self::RESULTS[$l['result']] ?? '') . ($l['note'] ? ': ' . $l['note'] : ''), 0, 255) ?: null,
            ];
            if (Decimal::isPositive((string) $pi['rest']) && Decimal::cmp($qty, $rest) >= 0) {
                $row['receive_all'] = true; // exactly what is left, without rounding in between
                $qty = $rest;
            } else {
                $qty = Decimal::isPositive((string) $pi['rest']) ? $qty : '0.0000';
                $row['qty'] = $qty;
            }
            $any = $any || Decimal::isPositive($qty);
            $send[] = $row;
            // Remember it in the unit the staff used.
            $posted[(int) $l['id']] = Decimal::cmp($qty, $convert($received)) === 0 ? Decimal::round($received, 4)
                : ($sameUnit ? $qty : Decimal::div(Decimal::mul($qty, (string) $pi['unit_factor'], 4), (string) $l['unit_factor'], 4));
        }

        return [$any ? $send : [], $posted];
    }

    private function lock(int $id): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin mengecek barang datang.');

        $d = $this->db->one('SELECT * FROM stockin_deliveries WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Pengecekan barang tidak ditemukan.');
        Outlet::check($d['outlet_id'], 'Pengecekan barang tidak ditemukan.');

        return $d;
    }

    private function editable(int $id): array
    {
        $d = $this->lock($id);
        if (!in_array($d['status'], ['draft', 'rejected'], true)) {
            throw ApiException::conflict($d['status'] === 'submitted' ? 'Hasil cek sudah dikirim dan menunggu Admin.' : 'Pengecekan ini sudah selesai.', 'already_submitted');
        }

        return $d;
    }
}
