<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Input;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/**
 * Opening / closing tasks set by the Owner/Admin: what to do, when (TaskSchedule), in which outlet and for which
 * group of employees, each with an optional example photo. A task without outlet applies to every outlet.
 * A task belongs to the opening report, the closing report, or both; "both" is still one task.
 * The order is kept per outlet and per report (hr_checklist_order), so ordering one never moves another.
 */
final class Checklists
{
    public const KINDS = ['opening' => 'Buka Toko', 'closing' => 'Tutup Toko'];
    /** Which report a task can be in. */
    public const SCOPES = self::KINDS + ['both' => 'Buka dan Tutup Toko'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    public function list(string $kind, bool $includeInactive): array
    {
        self::kind($kind);
        if ($includeInactive) {
            $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur daftar tugas.');
        }
        $one = !Outlet::isAll();
        $rows = $one ? TaskSchedule::active($this->db, $kind, (int) Outlet::current()['id'])
            : $this->db->all("SELECT * FROM hr_checklist_items WHERE kind IN (?, 'both') AND is_active = 1 AND (outlet_id IS NULL OR " . Outlet::sql() . ') ORDER BY sort_order, id', [$kind]);
        if ($includeInactive) {
            $rows = array_merge($rows, $this->db->all("SELECT * FROM hr_checklist_items WHERE kind IN (?, 'both') AND is_active = 0 AND (outlet_id IS NULL OR " . Outlet::sql() . ') ORDER BY sort_order, id', [$kind]));
        }
        $today = Support::today();
        $done = [];
        $checked = [];
        if ($one) {
            $outletId = (int) Outlet::current()['id'];
            $done = TaskSchedule::lastDone($this->db, $kind, $outletId, $today);
            foreach ($this->db->all('SELECT i.checklist_item_id AS id FROM hr_store_report_items i JOIN hr_store_reports r ON r.id = i.report_id WHERE i.checked = 1 AND r.outlet_id = ? AND r.business_date = ? AND r.kind = ?', [$outletId, $today, $kind]) as $r) {
                $checked[(int) $r['id']] = true;
            }
        }

        return [
            'kind' => $kind, 'label' => self::KINDS[$kind],
            'can_reorder' => $one && Outlet::current()['status'] === 'active',
            'items' => array_map(static fn (array $r): array => self::row($r) + [
                'next_due' => (bool) $r['is_active'] ? TaskSchedule::nextDue($r, $today) : null,
                // When it comes back after today's turn, for "Sudah dikerjakan · berikutnya …".
                'next_after' => (bool) $r['is_active'] ? TaskSchedule::nextDue($r, Outlet::addDays($today, 1)) : null,
                'status_today' => $one && (bool) $r['is_active'] ? TaskSchedule::status($r, $today, $done[(int) $r['id']] ?? null, isset($checked[(int) $r['id']])) : null,
            ], $rows),
            'positions' => $this->positions(),
        ];
    }

    /** Groups to choose from: the job titles used by employees. @return list<string> */
    private function positions(): array
    {
        return array_map(static fn (array $r): string => (string) $r['position'], $this->db->all(
            "SELECT MIN(TRIM(position)) AS position FROM hr_employees WHERE deleted_at IS NULL AND status = 'active' AND TRIM(COALESCE(position, '')) <> '' GROUP BY LOWER(TRIM(position)) ORDER BY 1"
        ));
    }

    public static function row(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'kind' => $r['kind'],
            'kind_label' => self::SCOPES[$r['kind']],
            'outlet_id' => $r['outlet_id'] !== null ? (int) $r['outlet_id'] : null,
            'outlet_name' => Outlet::name($r['outlet_id']),
            'positions' => TaskSchedule::positions($r),
            'schedule' => TaskSchedule::toArray($r),
            'category' => $r['category'],
            'title' => $r['title'],
            'description' => $r['description'],
            'instructions' => $r['instructions'],
            'is_required' => (bool) $r['is_required'],
            'photo_required' => (bool) $r['photo_required'],
            'photo_min' => (int) $r['photo_min'],
            'example_photo' => $r['example_photo_id'] !== null ? 'photos/' . (int) $r['example_photo_id'] : null,
            'sort_order' => (int) $r['sort_order'],
            'is_active' => (bool) $r['is_active'],
        ];
    }

    public function save(array $data, ?int $id = null, ?Photos $photos = null): array
    {
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur daftar tugas.');
        $in = new Input($data);
        $old = $id !== null ? $this->find($id) : null;
        $kind = $in->enum('kind', array_keys(self::SCOPES), $old['kind'] ?? null, 'Jenis laporan');
        $title = $in->str('title', 120, true, 'Nama tugas');
        $category = $in->str('category', 60, false, 'Kategori');
        $description = $in->str('description', 500, false, 'Deskripsi');
        $instructions = $in->str('instructions', 1000, false, 'Instruksi');
        $required = $in->bool('is_required', true);
        // A new task asks for a photo unless the Admin switches it off; an existing task keeps its own setting.
        $photo = $in->bool('photo_required', $old === null || (bool) $old['photo_required']);
        $photoMin = $photo ? ($in->int('photo_min', false, 1, 10, 'Jumlah foto') ?? 1) : 0;
        $active = $in->bool('is_active', true);
        $sort = $in->int('sort_order', false, 0, 9999, 'Urutan');
        $when = TaskSchedule::read($in);
        $example = $in->int('example_upload_id', false, 1, PHP_INT_MAX, 'Contoh foto');
        $outletId = $in->int('outlet_id', false, 1, 2147483647, 'Cabang');
        $in->done();
        self::globalAllowed($old !== null && $old['outlet_id'] === null || $outletId === null);
        if ($outletId !== null) {
            $outletId === (int) ($old['outlet_id'] ?? 0) || Outlet::permits($outletId) || throw ApiException::forbidden('Anda tidak memiliki akses ke cabang ini.', 'outlet_forbidden');
        }
        // Days before the schedule was set, or before the task came into this report, are never counted as missed.
        $same = $old !== null && ($old['kind'] === $kind || $kind !== 'both') && $old['freq'] === $when['freq'] && $old['freq_days'] === $when['freq_days']
            && ($old['freq_every'] === null ? null : (int) $old['freq_every']) === $when['freq_every'] && $old['freq_start'] === $when['freq_start'] && (bool) $old['is_active'];
        $since = $when['freq'] === 'daily' ? null : ($same ? $old['freq_since'] : Support::today());
        if ($sort === null) {
            $sort = $old !== null ? (int) $old['sort_order'] : (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM hr_checklist_items');
        }
        $values = [$category, $title, $description, $instructions, (int) $required, (int) $photo, $photoMin, $sort, (int) $active,
            $outletId, $when['positions'], $when['freq'], $when['freq_days'], $when['freq_every'], $when['freq_start'], $since];

        $id = $this->db->transaction(function () use ($id, $kind, $values, $old, $title, $example, $photos): int {
            if ($id === null) {
                $id = $this->db->insert(
                    'INSERT INTO hr_checklist_items (kind, category, title, description, instructions, is_required, photo_required, photo_min, sort_order, is_active,
                       outlet_id, positions, freq, freq_days, freq_every, freq_start, freq_since)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    array_merge([$kind], $values)
                );
                $this->audit->record('checklist.created', 'checklist', $id, $title, ['kind' => $kind]);
            } else {
                $this->db->run(
                    'UPDATE hr_checklist_items SET kind = ?, category = ?, title = ?, description = ?, instructions = ?, is_required = ?, photo_required = ?, photo_min = ?, sort_order = ?, is_active = ?,
                       outlet_id = ?, positions = ?, freq = ?, freq_days = ?, freq_every = ?, freq_start = ?, freq_since = ? WHERE id = ?',
                    array_merge([$kind], $values, [$id])
                );
                $this->audit->record('checklist.updated', 'checklist', $id, $title, ['before' => self::row($old)] + ($old['kind'] !== $kind ? ['moved' => self::SCOPES[$old['kind']] . ' → ' . self::SCOPES[$kind]] : []));
            }
            if ($example !== null && $photos !== null) {
                $photos->claim($example, 'checklist_example', 'checklist_example', $id);
                $this->useExample($id, $example, $old, $photos);
            }

            return $id;
        });

        return self::row($this->find($id));
    }

    public function reorder(string $kind, array $data): array
    {
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur daftar tugas.');
        self::kind($kind);
        $in = new Input($data);
        $ids = array_values(array_unique(array_map(static fn (mixed $x): int => is_numeric($x) ? (int) $x : 0, $in->list('ids', true, 200, 'Urutan'))));
        $in->done();
        $outletId = Outlet::id();
        $this->db->transaction(function () use ($ids, $kind, $outletId): void {
            $now = array_map(static fn (array $r): int => (int) $r['id'], TaskSchedule::active($this->db, $kind, $outletId));
            if (array_diff($ids, $now) !== []) {
                throw ApiException::validation(['ids' => 'Daftar tugas sudah berubah. Muat ulang halaman, lalu atur lagi.']);
            }
            // Tasks somebody else added meanwhile keep their place after the ones that were ordered.
            $order = array_merge($ids, array_values(array_diff($now, $ids)));
            foreach ($order as $i => $id) {
                $this->db->run('INSERT INTO hr_checklist_order (outlet_id, kind, checklist_item_id, position) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE position = VALUES(position)', [$outletId, $kind, $id, ($i + 1) * 10]);
            }
            // The report being filled in today follows at once. Sent and older reports stay as they were.
            $this->db->run(
                "UPDATE hr_store_report_items i JOIN hr_store_reports r ON r.id = i.report_id JOIN hr_checklist_order o ON o.checklist_item_id = i.checklist_item_id AND o.outlet_id = r.outlet_id AND o.kind = r.kind
                 SET i.sort_order = o.position WHERE r.outlet_id = ? AND r.kind = ? AND r.business_date = ? AND r.status = 'draft'",
                [$outletId, $kind, Support::today()]
            );
            $this->audit->record('checklist.reordered', 'checklist', null, self::KINDS[$kind], ['ids' => $order, 'outlet_id' => $outletId]);
        });

        return $this->list($kind, true);
    }

    public function setExample(int $id, Photos $photos, ?array $file): array
    {
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur contoh foto.');
        $item = $this->editable($id);
        $this->useExample($id, (int) $photos->store($file, 'checklist_example', $id)['id'], $item, $photos);

        return self::row($this->find($id));
    }

    /** Reports that were already made keep showing the example they were made with. */
    private function useExample(int $id, int $photoId, ?array $item, Photos $photos): void
    {
        if ($item !== null && $item['example_photo_id'] !== null) {
            $photos->softDelete((int) $item['example_photo_id']);
        }
        $this->db->run('UPDATE hr_checklist_items SET example_photo_id = ? WHERE id = ?', [$photoId, $id]);
        $this->audit->record('checklist.example_set', 'checklist', $id, (string) ($item['title'] ?? 'Tugas baru'));
    }

    public function removeExample(int $id): array
    {
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur contoh foto.');
        $item = $this->editable($id);
        $this->db->run('UPDATE hr_checklist_items SET example_photo_id = NULL WHERE id = ?', [$id]);
        $this->audit->record('checklist.example_removed', 'checklist', $id, (string) $item['title']);

        return self::row($this->find($id));
    }

    /** Deletes an unused task; a task used in a report is only deactivated (the report keeps its copy). */
    public function delete(int $id): array
    {
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur daftar tugas.');
        $item = $this->editable($id);
        $used = (int) $this->db->scalar('SELECT COUNT(*) FROM hr_store_report_items WHERE checklist_item_id = ?', [$id]) > 0;
        if ($used) {
            $this->db->run('UPDATE hr_checklist_items SET is_active = 0 WHERE id = ?', [$id]);
            $this->audit->record('checklist.deactivated', 'checklist', $id, (string) $item['title']);

            return ['deleted' => false, 'deactivated' => true];
        }
        $this->db->run('DELETE FROM hr_checklist_order WHERE checklist_item_id = ?', [$id]);
        $this->db->run('DELETE FROM hr_checklist_items WHERE id = ?', [$id]);
        $this->audit->record('checklist.deleted', 'checklist', $id, (string) $item['title']);

        return ['deleted' => true, 'deactivated' => false];
    }

    /** A task for every outlet may only be changed by who looks after every outlet. */
    private static function globalAllowed(bool $global): void
    {
        if ($global && !Outlet::coversAll()) {
            throw ApiException::forbidden('Tugas ini berlaku untuk semua cabang, jadi hanya bisa diubah Owner. Anda bisa membuat tugas khusus cabang Anda.', 'all_outlets_task');
        }
    }

    private function editable(int $id): array
    {
        $item = $this->find($id);
        self::globalAllowed($item['outlet_id'] === null);

        return $item;
    }

    private function find(int $id): array
    {
        $item = $this->db->one('SELECT * FROM hr_checklist_items WHERE id = ?', [$id]) ?? throw ApiException::notFound('Tugas tidak ditemukan.');
        if ($item['outlet_id'] !== null && !Outlet::permits($item['outlet_id'])) {
            throw ApiException::notFound('Tugas tidak ditemukan.');
        }

        return $item;
    }

    public static function kind(string $kind): void
    {
        if (!isset(self::KINDS[$kind])) {
            throw ApiException::notFound('Jenis laporan tidak dikenal.');
        }
    }
}
