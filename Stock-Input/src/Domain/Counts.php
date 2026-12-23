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
use VanDamik\StockInput\Stock\StockLedger;

/**
 * Physical stock counts ("Hitung Stok").
 *
 * - Admin picks which raw materials (inventory_items) staff must count and on which weekdays.
 * - Staff count physically (blind count: they do not see the system stock), add notes/photos,
 *   flag damaged/empty items and submit. Submitting NEVER changes stock: the system stock is
 *   only snapshotted to compute the difference.
 * - Admin approves (chosen lines become stock adjustments) or rejects (staff fix and resubmit).
 *
 * An approved difference is posted as the VARIANCE seen at counting time (physical − system at
 * submit), so sales made between counting and approval are not undone. It follows
 * Inventory-Purchase/docs/KONTRAK-STOK.md: one inventory_adjustments document + one ledger row
 * per item, balance rows locked in item order, unique ref_key, never below zero, ledger never edited.
 */
final class Counts
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly array $settings,
        private readonly string $ip = '',
        private readonly string $userAgent = '',
    ) {
    }

    // ------------------------------------------------------------------ admin: which items

    public function items(): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur hitung stok.');
        $rows = $this->db->all(
            "SELECT s.*, i.name, i.status AS item_status, u.code AS unit_code, c.name AS category, b.on_hand
             FROM stockin_check_items s JOIN inventory_items i ON i.id = s.inventory_item_id JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id LEFT JOIN inventory_stock_balances b ON b.item_id = i.id AND b.outlet_id = s.outlet_id
             WHERE " . Outlet::sql('s.outlet_id') . "
             ORDER BY s.is_active DESC, s.sort_order, i.name"
        );

        return ['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'outlet_name' => Outlet::isAll() ? Outlet::name($r['outlet_id']) : null, 'inventory_item_id' => (int) $r['inventory_item_id'], 'name' => $r['name'], 'unit' => $r['unit_code'],
            'category' => $r['category'], 'item_active' => $r['item_status'] === 'active', 'on_hand' => $r['on_hand'] !== null ? (string) $r['on_hand'] : '0',
            'weekdays' => (string) $r['weekdays'], 'photo_required' => (bool) $r['photo_required'], 'instructions' => $r['instructions'],
            'example_photo' => $r['example_photo_id'] !== null ? 'photos/' . (int) $r['example_photo_id'] : null,
            'sort_order' => (int) $r['sort_order'], 'is_active' => (bool) $r['is_active'],
        ], $rows)];
    }

    /** Raw materials from Inventory for the picker. */
    public function inventoryItems(): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur hitung stok.');
        $rows = $this->db->all(
            "SELECT i.id, i.name, u.code AS unit_code, c.name AS category, s.id AS check_id
             FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id LEFT JOIN inventory_categories c ON c.id = i.category_id
             LEFT JOIN stockin_check_items s ON s.inventory_item_id = i.id AND s.outlet_id = " . (int) Outlet::current()['id'] . "
             WHERE i.status = 'active' ORDER BY c.name, i.name"
        );

        return ['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'unit' => $r['unit_code'], 'category' => $r['category'], 'configured' => $r['check_id'] !== null,
        ], $rows)];
    }

    /** Adds several raw materials to the count list in one go (same days and photo rule). */
    public function addItems(array $data): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur hitung stok.');
        $in = new Input($data);
        $ids = array_values(array_unique(array_filter(array_map('intval', $in->list('inventory_item_ids', true, 200, 'Bahan')), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            $in->error('inventory_item_ids', 'Pilih minimal satu bahan.');
        }
        $in->done();
        $outletId = Outlet::id();
        $this->db->transaction(function () use ($ids, $data, $outletId): void {
            foreach ($ids as $itemId) {
                if ((int) $this->db->scalar('SELECT COUNT(*) FROM stockin_check_items WHERE outlet_id = ? AND inventory_item_id = ?', [$outletId, $itemId]) > 0) {
                    continue;
                }
                $this->saveItem(array_intersect_key($data, ['weekdays' => 1, 'photo_required' => 1]) + ['inventory_item_id' => $itemId]);
            }
        });

        return $this->items();
    }

    public function saveItem(array $data, ?int $id = null): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur hitung stok.');
        $in = new Input($data);
        $old = $id !== null ? ($this->db->one('SELECT * FROM stockin_check_items WHERE id = ?', [$id]) ?? throw ApiException::notFound('Bahan tidak ditemukan.')) : null;
        if ($old !== null) {
            Outlet::check($old['outlet_id'], 'Bahan tidak ditemukan.');
        }
        $itemId = $old !== null ? (int) $old['inventory_item_id'] : $in->int('inventory_item_id', true, 1, 2147483647, 'Bahan');
        $weekdays = $data['weekdays'] ?? ($old['weekdays'] ?? '1234567');
        if (!is_string($weekdays) || preg_match('/^[1-7]{1,7}$/', $weekdays) !== 1 || count(array_unique(str_split($weekdays))) !== strlen($weekdays)) {
            $in->error('weekdays', 'Pilih minimal satu hari pemeriksaan.');
        } else {
            $d = str_split($weekdays);
            sort($d);
            $weekdays = implode('', $d);
        }
        $photo = $in->bool('photo_required', (bool) ($old['photo_required'] ?? false));
        $instructions = array_key_exists('instructions', $data) ? $in->str('instructions', 500, false, 'Instruksi') : ($old['instructions'] ?? null);
        $active = $in->bool('is_active', (bool) ($old['is_active'] ?? true));
        $sort = $in->int('sort_order', false, 0, 9999, 'Urutan') ?? (int) ($old['sort_order'] ?? 0);
        $in->done();
        $item = $this->db->one("SELECT id, name, status FROM inventory_items WHERE id = ?", [$itemId]);
        if ($item === null || ($old === null && $item['status'] !== 'active')) {
            throw ApiException::validation(['inventory_item_id' => 'Bahan tidak ditemukan atau sudah nonaktif di Inventory.']);
        }
        try {
            $this->db->transaction(function () use ($old, $itemId, $weekdays, $photo, $instructions, $active, $sort, $item): void {
                if ($old === null) {
                    $id = $this->db->insert(
                        'INSERT INTO stockin_check_items (outlet_id, inventory_item_id, weekdays, photo_required, instructions, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [Outlet::id(), $itemId, $weekdays, (int) $photo, $instructions, $sort, (int) $active]
                    );
                    $this->audit->record('item.added', 'check_item', $id, (string) $item['name'], ['weekdays' => $weekdays, 'photo_required' => $photo]);
                } else {
                    $this->db->run('UPDATE stockin_check_items SET weekdays = ?, photo_required = ?, instructions = ?, sort_order = ?, is_active = ? WHERE id = ?',
                        [$weekdays, (int) $photo, $instructions, $sort, (int) $active, (int) $old['id']]);
                    $this->audit->record('item.updated', 'check_item', (int) $old['id'], (string) $item['name'], [
                        'before' => ['weekdays' => $old['weekdays'], 'photo_required' => (bool) $old['photo_required'], 'active' => (bool) $old['is_active']],
                        'after' => ['weekdays' => $weekdays, 'photo_required' => $photo, 'active' => $active],
                    ]);
                }
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                throw ApiException::conflict($item['name'] . ' sudah ada di daftar hitung.', 'already_configured');
            }
            throw $e;
        }

        return $this->items();
    }

    public function removeItem(int $id): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur hitung stok.');
        $s = $this->db->one('SELECT s.*, i.name FROM stockin_check_items s JOIN inventory_items i ON i.id = s.inventory_item_id WHERE s.id = ?', [$id]) ?? throw ApiException::notFound('Bahan tidak ditemukan.');
        Outlet::check($s['outlet_id'], 'Bahan tidak ditemukan.');
        $this->db->run('DELETE FROM stockin_check_items WHERE id = ?', [$id]);
        $this->audit->record('item.removed', 'check_item', $id, (string) $s['name']);

        return $this->items();
    }

    public function setExample(int $id, Photos $photos, ?array $file): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur contoh foto.');
        $s = $this->db->one('SELECT s.*, i.name FROM stockin_check_items s JOIN inventory_items i ON i.id = s.inventory_item_id WHERE s.id = ?', [$id]) ?? throw ApiException::notFound('Bahan tidak ditemukan.');
        Outlet::check($s['outlet_id'], 'Bahan tidak ditemukan.');
        $p = $photos->store($file, 'count_example', $id);
        if ($s['example_photo_id'] !== null) {
            $photos->softDelete((int) $s['example_photo_id']);
        }
        $this->db->run('UPDATE stockin_check_items SET example_photo_id = ? WHERE id = ?', [$p['id'], $id]);
        $this->audit->record('item.example_set', 'check_item', $id, (string) $s['name']);

        return $this->items();
    }

    public function removeExample(int $id, Photos $photos): array
    {
        $this->actor->require('items.manage', 'Anda tidak memiliki izin mengatur contoh foto.');
        $s = $this->db->one('SELECT * FROM stockin_check_items WHERE id = ?', [$id]) ?? throw ApiException::notFound('Bahan tidak ditemukan.');
        Outlet::check($s['outlet_id'], 'Bahan tidak ditemukan.');
        if ($s['example_photo_id'] !== null) {
            $photos->softDelete((int) $s['example_photo_id']);
            $this->db->run('UPDATE stockin_check_items SET example_photo_id = NULL WHERE id = ?', [$id]);
        }

        return $this->items();
    }

    // ------------------------------------------------------------------ staff: today's count

    /** The working day being counted; staff must be clocked in first when that rule is on. */
    private function context(bool $forWrite): string
    {
        if ($forWrite) {
            $this->actor->require('stock.input', 'Anda tidak memiliki izin menghitung stok.');
            Outlet::id(); // one outlet must be chosen
        }
        $att = AttendanceLink::forUser($this->db, $this->actor, $this->settings);
        if ($forWrite && $att['blocked']) {
            throw ApiException::conflict('Absen masuk dulu di aplikasi Karyawan, baru hitung stok.', 'attendance_required');
        }

        return $att['work_date'] ?? Support::today();
    }

    public function current(): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat hitung stok.');
        $date = $this->context(false);
        $att = AttendanceLink::forUser($this->db, $this->actor, $this->settings);
        $r = $this->db->one('SELECT * FROM stockin_counts WHERE outlet_id = ? AND business_date = ?', [(int) Outlet::current()['id'], $date]);
        if ($r !== null && $r['status'] !== 'draft') {
            return $this->detail($r) + ['can_edit' => !$att['blocked'] && $r['status'] === 'rejected', 'attendance_required' => $att['blocked']];
        }
        $out = $r !== null ? $this->detail($r) : [
            'id' => null, 'number' => null, 'business_date' => $date, 'status' => 'new', 'review_note' => null, 'reviewed_by_name' => null, 'note' => null, 'lines' => [],
        ];
        // Items the Admin added after the count was started appear too; they are stored with the first input.
        $known = array_column($out['lines'], 'item_id');
        foreach ($this->dueItems($date) as $i) {
            if (!in_array((int) $i['inventory_item_id'], $known, true)) {
                $out['lines'][] = $this->lineRow([
                    'id' => null, 'inventory_item_id' => $i['inventory_item_id'], 'item_name' => $i['name'], 'unit_code' => $i['unit_code'],
                    'photo_required' => $i['photo_required'], 'instructions' => $i['instructions'], 'example_photo_id' => $i['example_photo_id'],
                    'system_qty' => null, 'physical_qty' => null, 'difference' => null, 'item_condition' => 'ok', 'note' => null,
                    'counted_by_name' => null, 'counted_at' => null, 'decision' => 'pending', 'adjusted_qty' => null, 'category' => $i['category'],
                ], [], false);
            }
        }
        $out['progress'] = ['done' => count(array_filter($out['lines'], static fn (array $x): bool => $x['physical_qty'] !== null)), 'total' => count($out['lines'])];

        return $out + ['can_edit' => !$att['blocked'] && $out['lines'] !== [], 'attendance_required' => $att['blocked']];
    }

    public function saveLine(int $inventoryItemId, array $data): array
    {
        $in = new Input($data);
        $condition = $in->enum('condition', ['ok', 'damaged', 'empty'], 'ok', 'Kondisi');
        $qty = $condition === 'empty' ? '0' : $in->dec('physical_qty', 4, false, '0', false, '99999999999999', 'Stok fisik');
        $note = $in->str('note', 500, false, 'Catatan');
        if ($condition === 'damaged' && $note === null) {
            $in->error('note', 'Tuliskan barang yang rusak (jumlah dan keterangannya).');
        }
        $in->done();
        $date = $this->context(true);
        $this->db->transaction(function () use ($date, $inventoryItemId, $qty, $condition, $note): void {
            $r = $this->ensureEditable($date);
            $line = $this->db->one('SELECT id FROM stockin_count_lines WHERE count_id = ? AND inventory_item_id = ? FOR UPDATE', [(int) $r['id'], $inventoryItemId])
                ?? throw ApiException::notFound('Bahan ini tidak ada di hitungan stok hari ini.');
            $this->db->run(
                'UPDATE stockin_count_lines SET physical_qty = ?, item_condition = ?, note = ?, counted_by = ?, counted_by_name = ?, counted_at = UTC_TIMESTAMP() WHERE id = ?',
                [$qty, $condition, $note, $this->actor->userId, $this->actor->name, (int) $line['id']]
            );
        });

        return $this->current();
    }

    public function addPhoto(int $inventoryItemId, Photos $photos, ?array $file, ?bool $live, ?string $key = null): array
    {
        $date = $this->context(true);
        $lineId = $this->db->transaction(function () use ($date, $inventoryItemId): int {
            $r = $this->ensureEditable($date);
            $line = $this->db->one('SELECT id FROM stockin_count_lines WHERE count_id = ? AND inventory_item_id = ?', [(int) $r['id'], $inventoryItemId])
                ?? throw ApiException::notFound('Bahan ini tidak ada di hitungan stok hari ini.');

            return (int) $line['id'];
        });
        $photo = $photos->add($file, 'count_line', $lineId, $live, $key, function () use ($lineId): void {
            $status = $this->db->scalar('SELECT r.status FROM stockin_counts r JOIN stockin_count_lines l ON l.count_id = r.id WHERE l.id = ? FOR UPDATE', [$lineId]);
            if (!in_array($status, ['draft', 'rejected'], true)) {
                throw ApiException::conflict('Hitungan ini sudah dikirim.', 'already_submitted');
            }
        });

        return $key !== null ? ['photo' => $photo, 'item_id' => $inventoryItemId] : $this->current();
    }

    public function removePhoto(int $photoId, Photos $photos): array
    {
        $date = $this->context(true);
        $p = $this->db->one(
            "SELECT p.* FROM stockin_photos p JOIN stockin_count_lines l ON l.id = p.owner_id JOIN stockin_counts r ON r.id = l.count_id
             WHERE p.id = ? AND p.owner_type = 'count_line' AND p.deleted_at IS NULL AND r.outlet_id = ? AND r.business_date = ? AND r.status IN ('draft','rejected')",
            [$photoId, (int) Outlet::current()['id'], $date]
        ) ?? throw ApiException::notFound('Foto tidak ditemukan atau hitungan sudah dikirim.');
        if ((int) $p['uploaded_by'] !== $this->actor->userId && !$this->actor->can('stock.review')) {
            throw ApiException::forbidden('Hanya pengunggah yang dapat menghapus foto ini.', 'permission_denied');
        }
        $photos->softDelete($photoId);

        return $this->current();
    }

    public function submit(array $data): array
    {
        $in = new Input($data);
        $note = $in->str('note', 1000, false, 'Catatan');
        $in->done();
        $date = $this->context(true);
        $this->db->transaction(function () use ($date, $note): void {
            $r = $this->ensureEditable($date);
            $r = $this->db->one('SELECT * FROM stockin_counts WHERE id = ? FOR UPDATE', [(int) $r['id']]) ?? $r;
            if (!in_array($r['status'], ['draft', 'rejected'], true)) {
                throw ApiException::conflict('Hitungan ini sudah dikirim.', 'already_submitted');
            }
            $lines = $this->db->all('SELECT * FROM stockin_count_lines WHERE count_id = ? ORDER BY sort_order, item_name', [(int) $r['id']]);
            $photos = Photos::forOwners($this->db, 'count_line', array_map(static fn (array $l): int => (int) $l['id'], $lines));
            $missing = [];
            foreach ($lines as $l) {
                $why = [];
                if ($l['physical_qty'] === null) {
                    $why[] = 'stok fisik belum diisi';
                }
                if ((bool) $l['photo_required'] && count($photos[(int) $l['id']] ?? []) === 0) {
                    $why[] = 'foto wajib belum diunggah';
                }
                if ($why !== []) {
                    $missing[] = ['item_id' => (int) $l['inventory_item_id'], 'title' => (string) $l['item_name'], 'reason' => implode(', ', $why)];
                }
            }
            if ($missing !== []) {
                throw new ApiException(422, 'report_incomplete', 'Hitungan belum lengkap: ' . count($missing) . ' bahan belum selesai.', ['missing' => $missing]);
            }
            // Snapshot the system stock NOW: the difference is what the count found at this moment.
            $ids = array_map(static fn (array $l): int => (int) $l['inventory_item_id'], $lines);
            $onHand = [];
            if ($ids !== []) {
                $in = implode(',', array_map('intval', $ids));
                foreach ($this->db->all("SELECT item_id, on_hand FROM inventory_stock_balances WHERE outlet_id = " . (int) $r['outlet_id'] . " AND item_id IN ($in)") as $b) {
                    $onHand[(int) $b['item_id']] = (string) $b['on_hand'];
                }
            }
            $diffs = 0;
            foreach ($lines as $l) {
                $sys = Decimal::round($onHand[(int) $l['inventory_item_id']] ?? '0', 4);
                $diff = Decimal::sub((string) $l['physical_qty'], $sys, 4);
                $diffs += Decimal::isZero($diff) ? 0 : 1;
                $this->db->run("UPDATE stockin_count_lines SET system_qty = ?, difference = ?, decision = 'pending', adjustment_id = NULL, adjusted_qty = NULL WHERE id = ?", [$sys, $diff, (int) $l['id']]);
            }
            $resubmit = $r['status'] === 'rejected';
            $this->db->run(
                "UPDATE stockin_counts SET status = 'submitted', submitted_by = ?, submitted_by_name = ?, submitted_at = UTC_TIMESTAMP(), note = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, (int) $r['id']]
            );
            $this->audit->record($resubmit ? 'count.resubmitted' : 'count.submitted', 'count', (int) $r['id'], (string) $r['count_no'], [
                'date' => $date, 'lines' => count($lines), 'with_difference' => $diffs,
            ]);
        });

        return $this->current();
    }

    // ------------------------------------------------------------------ admin: review

    public function list(?string $status, ?string $from, ?string $to, int $limit, int $offset, int $page): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat hitung stok.');
        $where = [Outlet::sql('r.outlet_id')];
        $params = [];
        if (in_array($status, ['draft', 'submitted', 'approved', 'rejected'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($from !== null && $to !== null) {
            $where[] = 'r.business_date BETWEEN ? AND ?';
            array_push($params, $from, $to);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_counts r $sql", $params);
        $rows = $this->db->all(
            "SELECT r.*, (SELECT COUNT(*) FROM stockin_count_lines l WHERE l.count_id = r.id) AS n_lines,
                    (SELECT COUNT(*) FROM stockin_count_lines l WHERE l.count_id = r.id AND l.difference IS NOT NULL AND l.difference <> 0) AS n_diff
             FROM stockin_counts r $sql ORDER BY r.business_date DESC, r.id DESC LIMIT $limit OFFSET $offset",
            $params
        );

        return ['items' => array_map(fn (array $r): array => [
            'id' => (int) $r['id'], 'outlet_name' => Outlet::isAll() ? Outlet::name($r['outlet_id']) : null, 'number' => $r['count_no'], 'business_date' => $r['business_date'], 'status' => $r['status'],
            'submitted_by_name' => $r['submitted_by_name'], 'submitted_at' => $r['submitted_at'], 'reviewed_by_name' => $r['reviewed_by_name'],
            // Blind count: only reviewers learn whether something differed.
            'reviewed_at' => $r['reviewed_at'], 'lines' => (int) $r['n_lines'], 'with_difference' => $this->actor->can('stock.review') ? (int) $r['n_diff'] : null,
        ], $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    public function get(int $id): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat hitung stok.');
        $r = $this->db->one('SELECT * FROM stockin_counts WHERE id = ?', [$id]) ?? throw ApiException::notFound('Hitungan stok tidak ditemukan.');
        Outlet::check($r['outlet_id'], 'Hitungan stok tidak ditemukan.');

        return $this->detail($r);
    }

    /**
     * lines: [{line_id, action: "adjust"|"ignore"}] — lines not listed with a difference are adjusted,
     * lines without difference are recorded as "ignored" (nothing to change).
     */
    public function approve(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Anda tidak memiliki izin menyetujui hitung stok.');
        $in = new Input($data);
        $note = $in->str('note', 1000, false, 'Catatan');
        $choices = [];
        foreach ($in->list('lines', false, 500, 'Baris') as $i => $c) {
            if (!is_array($c) || !isset($c['line_id'], $c['action']) || !in_array($c['action'], ['adjust', 'ignore'], true)) {
                $in->error("lines.$i", 'Pilihan baris tidak valid.');
                continue;
            }
            $choices[(int) $c['line_id']] = $c['action'];
        }
        $in->done();

        $this->db->transaction(function () use ($id, $note, $choices): void {
            $r = $this->db->one('SELECT * FROM stockin_counts WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Hitungan stok tidak ditemukan.');
            Outlet::check($r['outlet_id'], 'Hitungan stok tidak ditemukan.');
            if ($r['status'] !== 'submitted') {
                throw ApiException::conflict('Hanya hitungan yang sedang menunggu pemeriksaan yang bisa disetujui.', 'not_submitted');
            }
            $lines = $this->db->all('SELECT * FROM stockin_count_lines WHERE count_id = ? ORDER BY inventory_item_id', [$id]);
            $toAdjust = [];
            foreach ($lines as $l) {
                $diff = (string) ($l['difference'] ?? '0');
                $action = $choices[(int) $l['id']] ?? 'adjust';
                if ($action === 'adjust' && !Decimal::isZero($diff)) {
                    $toAdjust[] = $l;
                } else {
                    $this->db->run("UPDATE stockin_count_lines SET decision = 'ignored' WHERE id = ?", [(int) $l['id']]);
                }
            }
            $posted = [];
            if ($toAdjust !== []) {
                $ledger = new StockLedger($this->db, (int) $r['outlet_id']);
                $ledger->lock(array_map(static fn (array $l): int => (int) $l['inventory_item_id'], $toAdjust));
                foreach ($toAdjust as $l) {
                    $posted[] = $this->postAdjustment($ledger, $r, $l);
                }
            }
            $this->db->run(
                "UPDATE stockin_counts SET status = 'approved', reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $id]
            );
            $this->audit->record('count.approved', 'count', $id, (string) $r['count_no'], ['adjustments' => $posted, 'note' => $note]);
        });

        return $this->get($id);
    }

    public function reject(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Anda tidak memiliki izin memeriksa hitung stok.');
        $in = new Input($data);
        $note = $in->str('note', 1000, true, 'Alasan penolakan');
        $in->done();
        $this->db->transaction(function () use ($id, $note): void {
            $r = $this->db->one('SELECT * FROM stockin_counts WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Hitungan stok tidak ditemukan.');
            Outlet::check($r['outlet_id'], 'Hitungan stok tidak ditemukan.');
            if ($r['status'] !== 'submitted') {
                throw ApiException::conflict('Hanya hitungan yang sedang menunggu pemeriksaan yang bisa ditolak.', 'not_submitted');
            }
            $this->db->run("UPDATE stockin_counts SET status = 'rejected', reviewed_by = ?, reviewed_by_name = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $id]);
            $this->audit->record('count.rejected', 'count', $id, (string) $r['count_no'], ['note' => $note]);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ internals

    /** Posts one approved difference as an Inventory adjustment document + ledger row (KONTRAK-STOK.md). */
    private function postAdjustment(StockLedger $ledger, array $r, array $l): array
    {
        $itemId = (int) $l['inventory_item_id'];
        $before = $ledger->onHand($itemId);
        $change = Decimal::round((string) $l['difference'], 4);
        $clamped = false;
        if (Decimal::isNegative(Decimal::add($before, $change, 4))) {
            // Stock was sold after counting: never go below zero, take out what is left.
            $change = Decimal::negate($before);
            $clamped = true;
        }
        if (Decimal::isZero($change)) {
            $this->db->run("UPDATE stockin_count_lines SET decision = 'ignored', adjusted_qty = 0 WHERE id = ?", [(int) $l['id']]);

            return ['item' => $l['item_name'], 'skipped' => 'stok sudah 0'];
        }
        $after = Decimal::add($before, $change, 4);
        $key = 'stock_count:' . (int) $r['id'] . ':' . $itemId;
        $reason = 'Hitung stok ' . $r['count_no'] . ' (dihitung ' . ($l['counted_by_name'] ?? $r['submitted_by_name']) . ')'
            . ($l['note'] ? ': ' . $l['note'] : '') . ($clamped ? ' — dibatasi agar stok tidak minus' : '');
        $reason = mb_substr($reason, 0, 255);
        $number = Support::nextNumber($this->db, 'inventory_sequences', 'ADJ', 'PS');
        $adjId = $this->db->insert(
            'INSERT INTO inventory_adjustments (outlet_id, adjustment_no, item_id, reason_code, reason, qty_before, qty_change, qty_after, idempotency_key, created_by, created_by_name)
             VALUES (?, ?, ?, \'count\', ?, ?, ?, ?, ?, ?, ?)',
            [(int) $r['outlet_id'], $number, $itemId, $reason, $before, $change, $after, $key, $this->actor->userId, $this->actor->name]
        );
        $movementId = $ledger->post([
            'item_id' => $itemId,
            'type' => Decimal::isPositive($change) ? 'adjustment_in' : 'adjustment_out',
            'qty_change' => $change,
            'source_type' => 'stock_count',
            'source_id' => $adjId,
            'source_ref' => $number,
            'ref_key' => 'adjustment:' . $key,
            'reason' => mb_substr('Stok opname (hitung fisik) — ' . $reason, 0, 255),
            'user_id' => $this->actor->userId,
            'user_name' => $this->actor->name,
        ]);
        $this->db->run('UPDATE inventory_adjustments SET movement_id = ? WHERE id = ?', [$movementId, $adjId]);
        $this->db->run("UPDATE stockin_count_lines SET decision = 'adjusted', adjustment_id = ?, adjusted_qty = ? WHERE id = ?", [$adjId, $change, (int) $l['id']]);
        // Same activity entry Inventory writes for its own adjustments, so it shows in Inventory's log.
        $this->db->run(
            'INSERT INTO inventory_audit_logs (outlet_id, action, actor_id, actor_name, target_type, target_id, target_label, context, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $r['outlet_id'], 'stock.adjusted', $this->actor->userId, $this->actor->name, 'item', (string) $itemId, $number,
                json_encode(['reason_code' => 'count', 'reason' => $reason, 'before' => $before, 'change' => $change, 'after' => $after, 'source' => 'stock_input:' . $r['count_no']], JSON_UNESCAPED_UNICODE),
                $this->ip !== '' ? mb_substr($this->ip, 0, 45) : null, $this->userAgent !== '' ? mb_substr($this->userAgent, 0, 255) : null]
        );

        return ['item' => $l['item_name'], 'adjustment' => $number, 'change' => $change, 'before' => $before, 'after' => $after, 'clamped' => $clamped];
    }

    /** @return list<array<string, mixed>> */
    private function dueItems(string $date): array
    {
        $weekday = (string) (new \DateTimeImmutable($date . ' 12:00:00', Support::timezone()))->format('N');

        return $this->db->all(
            "SELECT s.*, i.name, u.code AS unit_code, c.name AS category FROM stockin_check_items s
             JOIN inventory_items i ON i.id = s.inventory_item_id JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id
             WHERE s.outlet_id = ? AND s.is_active = 1 AND i.status = 'active' AND LOCATE(?, s.weekdays) > 0 ORDER BY s.sort_order, c.name, i.name",
            [(int) Outlet::current()['id'], $weekday]
        );
    }

    private function ensureEditable(string $date): array
    {
        $r = $this->db->one('SELECT * FROM stockin_counts WHERE outlet_id = ? AND business_date = ?', [(int) Outlet::current()['id'], $date]);
        if ($r === null) {
            $due = $this->dueItems($date);
            if ($due === []) {
                throw ApiException::conflict('Tidak ada bahan yang perlu dihitung hari ini.', 'nothing_due');
            }
            try {
                $number = Support::nextNumber($this->db, 'stockin_sequences', 'STK', 'HS');
                $id = $this->db->insert(
                    'INSERT INTO stockin_counts (outlet_id, count_no, business_date, status, created_by, created_by_name) VALUES (?, ?, ?, \'draft\', ?, ?)',
                    [Outlet::id(), $number, $date, $this->actor->userId, $this->actor->name]
                );
                $this->insertLines($id, $due, 0);
                $this->audit->record('count.started', 'count', $id, $number, ['date' => $date, 'lines' => count($due)]);
            } catch (\PDOException $e) {
                if (!Db::isDuplicateKey($e)) {
                    throw $e;
                }
            }
            $r = $this->db->one('SELECT * FROM stockin_counts WHERE outlet_id = ? AND business_date = ?', [(int) Outlet::current()['id'], $date]) ?? throw new \LogicException('stock report missing');
        }
        if (!in_array($r['status'], ['draft', 'rejected'], true)) {
            throw ApiException::conflict($r['status'] === 'approved' ? 'Hitungan stok hari ini sudah disetujui.' : 'Hitungan stok hari ini sudah dikirim dan menunggu pemeriksaan.', 'already_submitted');
        }
        if ($r['status'] === 'draft') {
            $known = array_map('intval', array_column($this->db->all('SELECT inventory_item_id FROM stockin_count_lines WHERE count_id = ?', [(int) $r['id']]), 'inventory_item_id'));
            $new = array_values(array_filter($this->dueItems($date), static fn (array $d): bool => !in_array((int) $d['inventory_item_id'], $known, true)));
            $this->insertLines((int) $r['id'], $new, count($known));
        }

        return $r;
    }

    /** @param list<array<string, mixed>> $items */
    private function insertLines(int $countId, array $items, int $from): void
    {
        foreach ($items as $i => $d) {
            $this->db->run(
                'INSERT IGNORE INTO stockin_count_lines (count_id, inventory_item_id, item_name, unit_code, photo_required, instructions, example_photo_id, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$countId, (int) $d['inventory_item_id'], $d['name'], $d['unit_code'], (int) $d['photo_required'], $d['instructions'], $d['example_photo_id'], $from + $i]
            );
        }
    }

    private function detail(array $r): array
    {
        $lines = $this->db->all(
            'SELECT l.*, c.name AS category FROM stockin_count_lines l JOIN inventory_items i ON i.id = l.inventory_item_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id WHERE l.count_id = ? ORDER BY l.sort_order, l.item_name',
            [(int) $r['id']]
        );
        $photos = Photos::forOwners($this->db, 'count_line', array_map(static fn (array $l): int => (int) $l['id'], $lines));
        $reviewer = $this->actor->can('stock.review');
        $rows = array_map(fn (array $l): array => $this->lineRow($l, $photos[(int) $l['id']] ?? [], $reviewer), $lines);

        return [
            'id' => (int) $r['id'], 'outlet_name' => Outlet::name($r['outlet_id']), 'number' => $r['count_no'], 'business_date' => $r['business_date'], 'status' => $r['status'],
            'created_by_name' => $r['created_by_name'], 'submitted_by_name' => $r['submitted_by_name'], 'submitted_at' => $r['submitted_at'],
            'note' => $r['note'], 'reviewed_by_name' => $r['reviewed_by_name'], 'reviewed_at' => $r['reviewed_at'], 'review_note' => $r['review_note'],
            'lines' => $rows, 'show_system' => $reviewer,
            'progress' => ['done' => count(array_filter($rows, static fn (array $x): bool => $x['physical_qty'] !== null)), 'total' => count($rows)],
        ];
    }

    private function lineRow(array $l, array $photos, bool $reviewer): array
    {
        return [
            'line_id' => $l['id'] !== null ? (int) $l['id'] : null,
            'item_id' => (int) $l['inventory_item_id'],
            'name' => $l['item_name'],
            'unit' => $l['unit_code'],
            'category' => $l['category'] ?? null,
            'photo_required' => (bool) $l['photo_required'],
            'instructions' => $l['instructions'],
            'example_photo' => $l['example_photo_id'] !== null ? 'photos/' . (int) $l['example_photo_id'] : null,
            'physical_qty' => $l['physical_qty'] !== null ? (string) $l['physical_qty'] : null,
            // Blind count: staff never see the system stock or the difference.
            'system_qty' => $reviewer && $l['system_qty'] !== null ? (string) $l['system_qty'] : null,
            'difference' => $reviewer && $l['difference'] !== null ? (string) $l['difference'] : null,
            'condition' => $l['item_condition'],
            'note' => $l['note'],
            'counted_by_name' => $l['counted_by_name'],
            'counted_at' => $l['counted_at'],
            'decision' => $l['decision'],
            'adjusted_qty' => $reviewer && $l['adjusted_qty'] !== null ? (string) $l['adjusted_qty'] : null,
            'photos' => $photos,
        ];
    }
}
