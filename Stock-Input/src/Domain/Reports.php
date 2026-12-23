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
 * "Lapor stok": a quick message with a photo — empty, almost empty, damaged. It never changes stock.
 *
 * A report of DAMAGED goods is also a loss ("Food Waste"). The item and the quantity are required, the cost
 * is looked up (WasteCost) and Cashflow books it by itself (Cashflow/src/Domain/Sync.php), once per report:
 *   rev 0  = reported before Food Waste existed; not booked
 *   rev 1+ = booked under the key "food_waste:<id>:<rev>"; every correction raises rev, so Cashflow
 *            takes the old amount back and books the new one
 *   waste_value NULL = no valid cost yet; nothing is booked until an Admin fills it in
 */
final class Reports
{
    public const KINDS = ['empty' => 'Habis', 'low' => 'Hampir habis', 'damaged' => 'Rusak', 'other' => 'Lainnya'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly array $settings,
    ) {
    }

    /** Raw materials to choose from (no stock numbers), and the units for goods that are not in the list. */
    public function items(): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melapor stok.');
        $rows = $this->db->all(
            "SELECT i.id, i.name, u.code AS unit_code, c.name AS category FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id
             LEFT JOIN inventory_categories c ON c.id = i.category_id WHERE i.status = 'active' ORDER BY i.name"
        );

        return [
            'items' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'unit' => $r['unit_code'], 'category' => $r['category']], $rows),
            'units' => array_column($this->db->all("SELECT code FROM inventory_units WHERE status = 'active' ORDER BY dimension DESC, factor, code"), 'code'),
        ];
    }

    public function create(array $data, ?array $file, Photos $photos, ?bool $live): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melapor stok.');
        $in = new Input($data);
        $kind = (string) $in->enum('kind', array_keys(self::KINDS), null, 'Masalah');
        $note = $in->str('note', 500, false, 'Catatan');
        $goods = $this->goods($in, $kind === 'damaged');
        $staged = $in->int('photo_id', false, 1, PHP_INT_MAX, 'Foto'); // sent while the form was being filled in
        $key = (string) ($data['request_key'] ?? '');
        if (!Support::isUuidish($key)) {
            $in->error('request_key', 'Muat ulang halaman lalu coba lagi.');
        }
        if ($kind === 'damaged' && $file === null && $staged === null && $this->settings['problem_photo_required']) {
            $in->error('file', 'Ambil foto barang yang rusak.');
        }
        if ($kind === 'other' && $note === null) {
            $in->error('note', 'Tuliskan apa yang terjadi.');
        }
        $in->done();
        $same = fn (): ?array => $this->db->one('SELECT id FROM stockin_reports WHERE request_key = ? AND created_by = ?', [$key, $this->actor->userId]);
        $before = $same();
        if ($before !== null) {
            return $this->get((int) $before['id']); // the same tap arrived twice
        }
        $outletId = Outlet::id();
        $date = $this->workDate($outletId);
        $waste = $kind === 'damaged' ? $this->waste($goods, $outletId) : null;
        try {
            $id = $this->db->transaction(function () use ($kind, $goods, $note, $key, $file, $staged, $photos, $live, $outletId, $date, $waste): int {
                $number = Support::nextNumber($this->db, 'stockin_sequences', 'RPT', 'LP');
                $id = $this->db->insert(
                    'INSERT INTO stockin_reports (outlet_id, business_date, report_no, kind, inventory_item_id, item_name, unit_code, qty, unit_cost, cost_source, waste_value, rev,
                        note, request_key, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$outletId, $date, $number, $kind, $goods['item_id'], $goods['name'], $goods['unit'], $goods['qty'], $waste['unit_cost'] ?? null, $waste['source'] ?? null,
                        $waste['value'] ?? null, $kind === 'damaged' ? 1 : 0, $note, $key, $this->actor->userId, $this->actor->name]
                );
                if ($staged !== null) {
                    $photos->claim($staged, 'report', $id);
                } elseif ($file !== null) {
                    $photos->store($file, 'report', $id, $live);
                }
                $this->audit->record('report.created', 'report', $id, $number, ['kind' => self::KINDS[$kind], 'item' => $goods['name']]
                    + ($kind === 'damaged' ? ['qty' => Decimal::trim((string) $goods['qty']) . ' ' . $goods['unit'], 'value' => $waste['value'] ?? 'belum ada harga'] : []));

                return $id;
            });
        } catch (\PDOException $e) {
            $done = Db::isDuplicateKey($e) ? $same() : null; // two taps at the same moment
            if ($done === null) {
                throw $e;
            }
            $id = (int) $done['id'];
        }

        return $this->get($id);
    }

    /** Corrects a report of damaged goods (wrong item or quantity). The old numbers stay in the activity log. */
    public function correct(int $id, array $data): array
    {
        $r = $this->row($id);
        if ($r['kind'] !== 'damaged') {
            throw ApiException::conflict('Hanya laporan barang rusak yang bisa dikoreksi.', 'not_correctable');
        }
        $in = new Input($data);
        $goods = $this->goods($in, true);
        $note = array_key_exists('note', $data) ? $in->str('note', 500, false, 'Catatan') : $r['note'];
        $reason = $in->str('reason', 255, true, 'Alasan koreksi');
        $in->done();
        $this->db->transaction(function () use ($id, $goods, $note, $reason): void {
            $r = $this->lock($id);
            $this->requireChange($r);
            $sameItem = (int) $r['inventory_item_id'] === (int) $goods['item_id'] && $r['item_name'] === $goods['name'] && $r['unit_code'] === $goods['unit'];
            // The cost that was valid for this item stays; another item gets its own cost.
            $waste = $sameItem && $r['unit_cost'] !== null
                ? ['unit_cost' => (string) $r['unit_cost'], 'source' => $r['cost_source'], 'value' => WasteCost::value((string) $goods['qty'], (string) $r['unit_cost'])]
                : $this->waste($goods, (int) $r['outlet_id']);
            $this->db->run(
                'UPDATE stockin_reports SET inventory_item_id = ?, item_name = ?, unit_code = ?, qty = ?, unit_cost = ?, cost_source = ?, waste_value = ?, note = ?, rev = rev + 1,
                        corrected_by_name = ?, corrected_at = UTC_TIMESTAMP(), correct_reason = ? WHERE id = ?',
                [$goods['item_id'], $goods['name'], $goods['unit'], $goods['qty'], $waste['unit_cost'] ?? null, $waste['source'] ?? null, $waste['value'] ?? null, $note, $this->actor->name, $reason, $id]
            );
            $show = static fn (string $name, ?string $qty, ?string $unit, mixed $value): array => ['item' => $name, 'qty' => $qty === null ? null : Decimal::trim($qty) . ' ' . $unit, 'value' => $value === null ? null : (int) $value];
            $this->audit->record('report.corrected', 'report', $id, (string) $r['report_no'], [
                'reason' => $reason,
                'before' => $show((string) $r['item_name'], $r['qty'] === null ? null : (string) $r['qty'], $r['unit_code'], $r['waste_value']),
                'after' => $show((string) $goods['name'], (string) $goods['qty'], $goods['unit'], $waste['value'] ?? null),
            ]);
        });

        return $this->get($id);
    }

    public function cancel(int $id, array $data): array
    {
        $this->row($id);
        $in = new Input($data);
        $reason = $in->str('reason', 255, true, 'Alasan pembatalan');
        $in->done();
        $this->db->transaction(function () use ($id, $reason): void {
            $r = $this->lock($id);
            if ($r['status'] === 'cancelled') {
                return; // the same tap arrived twice
            }
            $this->requireChange($r);
            $this->db->run(
                "UPDATE stockin_reports SET status = 'cancelled', cancelled_by_name = ?, cancelled_at = UTC_TIMESTAMP(), cancel_reason = ? WHERE id = ?",
                [$this->actor->name, $reason, $id]
            );
            $this->audit->record('report.cancelled', 'report', $id, (string) $r['report_no'], ['item' => $r['item_name'], 'reason' => $reason, 'value' => $r['waste_value'] === null ? null : (int) $r['waste_value']]);
        });

        return $this->get($id);
    }

    /** Admin fills in (or changes) what one unit costs, when the system did not know it. */
    public function setCost(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Hanya Owner/Admin yang dapat mengisi harga bahan rusak.');
        $r = $this->row($id);
        $in = new Input($data);
        $price = $in->dec('price', 2, true, '0', true, '9999999999', 'Harga');
        $unit = $in->str('unit', 16, true, 'Satuan harga');
        $factor = null;
        foreach (WasteCost::units($this->db, $r['unit_code']) as $u) {
            $factor = $u['code'] === $unit ? $u['factor'] : $factor;
        }
        if ($unit !== null && $factor === null) {
            $in->error('unit', 'Satuan harga tidak cocok dengan satuan barang.');
        }
        $in->done();
        $this->db->transaction(function () use ($id, $price, $factor, $unit): void {
            $r = $this->lock($id);
            if ($r['kind'] !== 'damaged' || $r['status'] === 'cancelled' || $r['qty'] === null || !Decimal::isPositive((string) $r['qty'])) {
                throw ApiException::conflict('Laporan ini tidak bisa diberi harga. Koreksi dulu barang dan jumlahnya.', 'not_correctable');
            }
            $cost = Decimal::div((string) $price, (string) $factor, 6);
            $value = WasteCost::value((string) $r['qty'], $cost);
            $this->db->run(
                "UPDATE stockin_reports SET unit_cost = ?, cost_source = 'admin', waste_value = ?, rev = rev + 1, cost_by_name = ?, cost_at = UTC_TIMESTAMP() WHERE id = ?",
                [$cost, $value, $this->actor->name, $id]
            );
            $this->audit->record('report.cost_set', 'report', $id, (string) $r['report_no'], [
                'item' => $r['item_name'], 'price' => Decimal::trim((string) $price) . ' / ' . $unit, 'before' => $r['waste_value'] === null ? null : (int) $r['waste_value'], 'after' => $value,
            ]);
        });

        return $this->get($id);
    }

    public function done(int $id, array $data): array
    {
        $this->actor->require('stock.review', 'Hanya Owner/Admin yang dapat menyelesaikan laporan.');
        $in = new Input($data);
        $note = $in->str('note', 500, false, 'Catatan');
        $in->done();
        $r = $this->row($id);
        if ($this->db->run("UPDATE stockin_reports SET status = 'done', done_by_name = ?, done_at = UTC_TIMESTAMP(), done_note = ? WHERE id = ? AND status = 'open'", [$this->actor->name, $note, $id]) > 0) {
            $this->audit->record('report.done', 'report', $id, (string) $r['report_no'], ['item' => $r['item_name'], 'note' => $note]);
        }

        return $this->get($id);
    }

    /** Staff see their own reports; reviewers see everyone's. */
    public function list(?string $status, int $limit, int $offset, int $page): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat laporan stok.');
        $where = [Outlet::sql()];
        $params = [];
        if (!$this->actor->can('stock.review')) {
            $where[] = 'created_by = ?';
            $params[] = $this->actor->userId;
        }
        if (in_array($status, ['open', 'done', 'cancelled'], true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        } elseif ($status === 'need_cost') {
            $where[] = self::NEEDS_COST;
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_reports $sql", $params);
        $rows = $this->db->all("SELECT * FROM stockin_reports $sql ORDER BY status = 'open' DESC, id DESC LIMIT $limit OFFSET $offset", $params);
        $photos = Photos::forOwners($this->db, 'report', array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return ['items' => array_map(fn (array $r): array => $this->shape($r, $photos[(int) $r['id']] ?? []), $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    /** Damaged goods whose value is not known yet. */
    public const NEEDS_COST = "kind = 'damaged' AND rev > 0 AND status <> 'cancelled' AND waste_value IS NULL";

    public function get(int $id): array
    {
        return $this->shape($this->row($id), Photos::forOwners($this->db, 'report', [$id])[$id] ?? []);
    }

    // ------------------------------------------------------------------ internals

    /**
     * The goods of a report: a raw material from Inventory (its own unit) or a written name with a unit from the list.
     *
     * @return array{item_id: ?int, name: ?string, unit: ?string, qty: ?string}
     */
    private function goods(Input $in, bool $damaged): array
    {
        $itemId = $in->int('inventory_item_id', false, 1, 2147483647, 'Barang');
        $name = $in->str('item_name', 120, $itemId === null, 'Nama barang');
        $unit = $in->str('unit_code', 16, false, 'Satuan');
        $qty = $in->dec('qty', 4, $damaged, '0', $damaged, '99999999999', $damaged ? 'Jumlah yang rusak' : 'Jumlah');
        if ($itemId !== null) {
            $item = $this->db->one('SELECT i.name, u.code FROM inventory_items i JOIN inventory_units u ON u.id = i.base_unit_id WHERE i.id = ?', [$itemId]);
            if ($item === null) {
                $in->error('inventory_item_id', 'Barang tidak ditemukan.');
            } else {
                $name = (string) $item['name'];
                $unit = (string) $item['code']; // always the unit of the master data
            }
        } elseif ($unit !== null && $this->db->scalar("SELECT id FROM inventory_units WHERE code = ? AND status = 'active'", [$unit]) === null) {
            $in->error('unit_code', 'Pilih satuan dari daftar.');
        } elseif ($damaged && $unit === null) {
            $in->error('unit_code', 'Pilih satuan barang.');
        }

        return ['item_id' => $itemId, 'name' => $name, 'unit' => $unit, 'qty' => $qty];
    }

    /** @return array{unit_cost: string, source: string, value: int}|null null = there is no valid cost */
    private function waste(array $goods, int $outletId): ?array
    {
        $cost = $goods['item_id'] === null ? null : WasteCost::forItem($this->db, (int) $goods['item_id'], $outletId);

        return $cost === null ? null : $cost + ['value' => WasteCost::value((string) $goods['qty'], $cost['unit_cost'])];
    }

    /** Admins always; the reporter on the same working day, as long as nobody handled the report. */
    private function mayChange(array $r): bool
    {
        if ($r['status'] === 'cancelled') {
            return false;
        }

        return $this->actor->can('stock.review')
            || ((int) $r['created_by'] === $this->actor->userId && $r['status'] === 'open' && (string) $r['business_date'] === $this->workDate((int) $r['outlet_id']));
    }

    /** The date of the reporter's open work session (also after midnight), otherwise today's business date. */
    private function workDate(int $outletId): string
    {
        try {
            $date = $this->db->scalar("SELECT work_date FROM hr_attendance WHERE user_id = ? AND outlet_id = ? AND status = 'open' ORDER BY work_date DESC LIMIT 1", [$this->actor->userId, $outletId]);
        } catch (\PDOException) {
            $date = null; // Karyawan module not installed
        }

        return (string) ($date ?: Outlet::businessDate(null, $outletId));
    }

    private function requireChange(array $r): void
    {
        if (!$this->mayChange($r)) {
            throw $r['status'] === 'cancelled'
                ? ApiException::conflict('Laporan ini sudah dibatalkan.', 'already_cancelled')
                : ApiException::forbidden('Laporan ini sudah ditangani atau dari hari sebelumnya. Minta Admin mengubahnya.', 'permission_denied');
        }
    }

    private function lock(int $id): array
    {
        return $this->db->one('SELECT * FROM stockin_reports WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Laporan tidak ditemukan.');
    }

    private function row(int $id): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat laporan stok.');
        $r = $this->db->one('SELECT * FROM stockin_reports WHERE id = ?', [$id]);
        if ($r === null || !Outlet::allows($r['outlet_id']) || (!$this->actor->can('stock.review') && (int) $r['created_by'] !== $this->actor->userId)) {
            throw ApiException::notFound('Laporan tidak ditemukan.');
        }

        return $r;
    }

    private function shape(array $r, array $photos): array
    {
        $review = $this->actor->can('stock.review');
        $damaged = $r['kind'] === 'damaged';

        return [
            'id' => (int) $r['id'], 'number' => $r['report_no'], 'kind' => $r['kind'], 'kind_label' => self::KINDS[$r['kind']], 'item_name' => $r['item_name'],
            'item_id' => $r['inventory_item_id'] !== null ? (int) $r['inventory_item_id'] : null, 'unit' => $r['unit_code'], 'qty' => $r['qty'] !== null ? Decimal::trim((string) $r['qty']) : null,
            'note' => $r['note'], 'status' => $r['status'], 'created_by_name' => $r['created_by_name'], 'created_at' => $r['created_at'],
            'business_date' => $r['business_date'], 'outlet_id' => (int) $r['outlet_id'], 'outlet_name' => Outlet::name($r['outlet_id']),
            'done_by_name' => $r['done_by_name'], 'done_at' => $r['done_at'], 'done_note' => $r['done_note'],
            'cancelled_by_name' => $r['cancelled_by_name'], 'cancelled_at' => $r['cancelled_at'], 'cancel_reason' => $r['cancel_reason'],
            'corrected_by_name' => $r['corrected_by_name'], 'corrected_at' => $r['corrected_at'], 'correct_reason' => $r['correct_reason'],
            // Staff never see prices in this app.
            'waste' => $review && $damaged ? [
                'value' => $r['waste_value'] !== null ? (int) $r['waste_value'] : null,
                'unit_cost' => $r['unit_cost'] !== null ? Decimal::trim((string) $r['unit_cost']) : null,
                'source' => $r['cost_source'], 'source_label' => WasteCost::SOURCES[$r['cost_source'] ?? ''] ?? null,
                'needs_cost' => $r['status'] !== 'cancelled' && (int) $r['rev'] > 0 && $r['waste_value'] === null,
                'units' => WasteCost::units($this->db, $r['unit_code']),
            ] : null,
            'photos' => $photos,
            'can' => [
                'correct' => $damaged && $this->mayChange($r),
                'cancel' => $this->mayChange($r),
                'cost' => $review && $damaged && $r['status'] !== 'cancelled' && $r['qty'] !== null,
                'done' => $review && $r['status'] === 'open',
            ],
        ];
    }
}
