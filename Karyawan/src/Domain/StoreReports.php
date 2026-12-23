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
 * Opening / closing store reports: one per kind per outlet per business date, filled by whoever is on duty.
 *
 * Only the tasks that are due that day (TaskSchedule) are in the report, and an employee only sees the tasks
 * for everyone and for their own group (jabatan). The order of Flow applies: the opening report waits for the
 * cashier to be opened; the closing report waits for the closing hour and for the cashier to be closed.
 *
 * Every tick, note and photo is saved on the server immediately (a lost connection never loses finished work).
 * The report copies the tasks when it is first touched, so later changes to the task list do not change it.
 * Submitting is refused while a required task is unticked or a required photo is missing — unless an Admin
 * granted "report_incomplete" for that day. Tasks of a group nobody of which is on duty that day are not required.
 */
final class StoreReports
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /**
     * What the actor works on: their open attendance decides outlet and business date.
     *
     * @return array{date: string, outlet: int, e: ?array, att: ?array, position: ?string, admin: bool}
     */
    private function context(): array
    {
        $e = Employees::byUser($this->db, $this->actor->userId);
        $att = $e !== null ? Flow::openAttendance($this->db, (int) $e['id']) : null;

        return ['date' => (string) ($att['work_date'] ?? Support::today()), 'outlet' => (int) ($att['outlet_id'] ?? Outlet::current()['id']),
            'e' => $e, 'att' => $att, 'position' => $e['position'] ?? null, 'admin' => $this->actor->can('hr.manage')];
    }

    /** Why this report cannot be filled in now. @return array{code: string, message: string}|null */
    private function locked(string $kind, array $c): ?array
    {
        if ($c['admin']) {
            return null;
        }
        if ($c['att'] === null || $c['e'] === null) {
            return ['code' => 'attendance_required', 'message' => 'Lakukan absen masuk terlebih dahulu sebelum mengisi laporan.'];
        }
        $pos = new PosLink($this->db);
        $b = $kind === 'opening' ? Flow::openingReportBlockers($this->db, $c['e'], $c['att'], $pos) : Flow::closingReportBlockers($this->db, $c['e'], $c['att'], $pos);
        // Closing starts after opening is finished.
        if ($b === [] && $kind === 'closing' && (bool) $c['att']['opening_duty'] && !Flow::reportDone($this->db, 'opening', $c['outlet'], $c['date'])
            && !Overrides::has($this->db, (int) $c['e']['id'], $c['date'], 'clock_out')) {
            return ['code' => 'opening_report_missing', 'message' => 'Selesaikan laporan buka toko dulu.'];
        }

        return $b[0] ?? null;
    }

    private function writable(string $kind): array
    {
        Checklists::kind($kind);
        $this->actor->require('reports.submit', 'Anda tidak memiliki izin mengisi laporan.');
        $c = $this->context();
        Outlet::check($c['outlet']);
        $lock = $this->locked($kind, $c);
        if ($lock !== null) {
            throw ApiException::conflict($lock['message'], $lock['code']);
        }

        return $c;
    }

    /** Today's report of this kind; when nothing was saved yet, a preview of the tasks that are due. */
    public function current(string $kind): array
    {
        Checklists::kind($kind);
        if (!$this->actor->can('reports.submit') && !$this->actor->can('hr.view')) {
            throw ApiException::forbidden('Anda tidak memiliki izin melihat laporan.', 'permission_denied');
        }
        $c = $this->context();
        $head = ['kind' => $kind, 'label' => Checklists::KINDS[$kind], 'business_date' => $c['date'], 'outlet_name' => Outlet::name($c['outlet'])];
        $lock = $this->locked($kind, $c);
        // Before the closing hour, and before the steps in front of it are done: only the reason, nothing else.
        if ($lock !== null && $kind === 'closing') {
            return ['id' => null, 'status' => 'locked', 'locked' => $lock, 'items' => [], 'progress' => ['done' => 0, 'total' => 0], 'can_edit' => false] + $head;
        }
        $r = $this->db->one('SELECT * FROM hr_store_reports WHERE outlet_id = ? AND kind = ? AND business_date = ?', [$c['outlet'], $kind, $c['date']]);
        $canEdit = $this->actor->can('reports.submit') && $lock === null;
        if ($r !== null) {
            return ['locked' => $lock, 'can_edit' => $canEdit && $r['status'] === 'draft'] + $this->detail($r, $c['admin'] ? null : (string) $c['position']);
        }
        $items = array_values(array_filter(TaskSchedule::due($this->db, $kind, $c['outlet'], $c['date']), static fn (array $i): bool => $c['admin'] || TaskSchedule::isFor($i, $c['position'])));

        return self::blank($items, $c['date']) + ['locked' => $lock, 'can_edit' => $canEdit] + $head;
    }

    /**
     * What an employee will see, for the Admin: the same answer as a report nobody has started. Reads only.
     * @param bool $all every active task instead of only the ones that are due today
     */
    public function preview(string $kind, bool $all, ?string $position): array
    {
        Checklists::kind($kind);
        $this->actor->require('checklist.manage', 'Anda tidak memiliki izin mengatur daftar tugas.');
        if (Outlet::isAll()) {
            throw ApiException::conflict('Pilih satu cabang dulu di bagian atas.', 'outlet_required');
        }
        $outletId = (int) Outlet::current()['id'];
        $date = Support::today();
        $items = $all ? array_map(static fn (array $i): array => $i + ['due_date' => $date], TaskSchedule::active($this->db, $kind, $outletId)) : TaskSchedule::due($this->db, $kind, $outletId, $date);
        if ($position !== null) {
            $items = array_values(array_filter($items, static fn (array $i): bool => TaskSchedule::isFor($i, $position)));
        }

        return ['kind' => $kind, 'label' => Checklists::KINDS[$kind], 'business_date' => $date, 'outlet_name' => Outlet::name($outletId)] + self::blank($items, $date) + ['locked' => null, 'can_edit' => true];
    }

    /** A report nobody has touched yet. */
    private static function blank(array $items, string $date): array
    {
        return [
            'id' => null, 'status' => 'new',
            'items' => array_map(static fn (array $i): array => self::itemRow(['id' => null, 'checklist_item_id' => $i['id'], 'checked' => 0, 'note' => null, 'checked_by_name' => null, 'checked_at' => null] + $i, [], $date, $i), $items),
            'progress' => ['done' => 0, 'total' => count($items)],
        ];
    }

    /** Ticks/unticks a task and/or saves its note. */
    public function saveItem(string $kind, int $checklistItemId, array $data): array
    {
        Checklists::kind($kind);
        $in = new Input($data);
        $checked = array_key_exists('checked', $data) ? $in->bool('checked') : null;
        $note = array_key_exists('note', $data) ? $in->str('note', 500, false, 'Catatan') : false;
        $in->done();
        $c = $this->writable($kind);

        $this->db->transaction(function () use ($kind, $c, $checklistItemId, $checked, $note): void {
            $report = $this->ensureDraft($kind, $c);
            $item = $this->task($report, $checklistItemId, $c, true);
            $sets = [];
            $params = [];
            if ($checked !== null) {
                $sets[] = 'checked = ?, checked_by = ?, checked_by_name = ?, checked_at = ' . ($checked ? 'UTC_TIMESTAMP()' : 'NULL');
                array_push($params, (int) $checked, $checked ? $this->actor->userId : null, $checked ? $this->actor->name : null);
            }
            if ($note !== false) {
                $sets[] = 'note = ?';
                $params[] = $note;
            }
            if ($sets !== []) {
                $this->db->run('UPDATE hr_store_report_items SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge($params, [(int) $item['id']]));
                $this->db->run('UPDATE hr_store_reports SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [(int) $report['id']]);
            }
        });

        return $this->current($kind);
    }

    /**
     * Several photos may arrive at the same time, and the same photo may arrive twice (key = made by the browser).
     * With a key only the photo is returned; the page refreshes itself when all photos are in.
     */
    public function addPhoto(string $kind, int $checklistItemId, Photos $photos, ?array $file, ?bool $live = null, ?string $key = null): array
    {
        $c = $this->writable($kind);
        $sent = $photos->sent($key);
        if ($sent !== null) {
            return $this->sentPhoto($sent, $kind, $checklistItemId, $c);
        }
        $name = $photos->write($file);
        try {
            $photo = $this->db->transaction(function () use ($kind, $c, $checklistItemId, $photos, $name, $live, $key): array {
                $report = $this->ensureDraft($kind, $c);
                // Waits for a "Kirim" that is being handled, so no photo is added to a report that was just sent.
                if ($this->db->scalar('SELECT status FROM hr_store_reports WHERE id = ? FOR UPDATE', [(int) $report['id']]) !== 'draft') {
                    throw ApiException::conflict('Laporan ini sudah dikirim.', 'already_submitted');
                }
                $itemId = (int) $this->task($report, $checklistItemId, $c, true)['id'];
                if (count($this->db->all("SELECT id FROM hr_photos WHERE owner_type = 'report_item' AND owner_id = ? AND deleted_at IS NULL FOR UPDATE", [$itemId])) >= 10) {
                    throw ApiException::validation(['file' => 'Maksimal 10 foto per tugas.']);
                }

                return $photos->insert($name, 'report_item', $itemId, $live, $key);
            });
        } catch (\Throwable $e) {
            $photos->forget($name);
            $sent = $e instanceof \PDOException && Db::isDuplicateKey($e) ? $photos->sent($key) : null;

            return $sent !== null ? $this->sentPhoto($sent, $kind, $checklistItemId, $c) : throw $e;
        }

        return $key !== null ? ['photo' => $photo, 'item_id' => $checklistItemId] : $this->current($kind);
    }

    /** The photo was already received: only when it is really in this task of this report. */
    private function sentPhoto(array $p, string $kind, int $checklistItemId, array $c): array
    {
        $here = $p['owner_type'] === 'report_item' && (int) $this->db->scalar(
            'SELECT COUNT(*) FROM hr_store_report_items i JOIN hr_store_reports r ON r.id = i.report_id WHERE i.id = ? AND i.checklist_item_id = ? AND r.kind = ? AND r.outlet_id = ? AND r.business_date = ?',
            [(int) $p['owner_id'], $checklistItemId, $kind, $c['outlet'], $c['date']]
        ) > 0;
        if (!$here) {
            throw ApiException::conflict('Foto ini sudah dipakai di tempat lain. Ambil foto lagi.', 'photo_unavailable');
        }

        return ['photo' => Photos::row($p), 'item_id' => $checklistItemId];
    }

    public function removePhoto(string $kind, int $photoId, Photos $photos): array
    {
        $c = $this->writable($kind);
        $p = $this->db->one(
            "SELECT p.* FROM hr_photos p JOIN hr_store_report_items i ON i.id = p.owner_id JOIN hr_store_reports r ON r.id = i.report_id
             WHERE p.id = ? AND p.owner_type = 'report_item' AND p.deleted_at IS NULL AND r.kind = ? AND r.outlet_id = ? AND r.business_date = ? AND r.status = 'draft'",
            [$photoId, $kind, $c['outlet'], $c['date']]
        ) ?? throw ApiException::notFound('Foto tidak ditemukan atau laporan sudah dikirim.');
        if ((int) $p['uploaded_by'] !== $this->actor->userId && !$this->actor->can('hr.manage')) {
            throw ApiException::forbidden('Hanya pengunggah yang dapat menghapus foto ini.', 'permission_denied');
        }
        $photos->softDelete($photoId);

        return $this->current($kind);
    }

    public function submit(string $kind, array $data): array
    {
        Checklists::kind($kind);
        $in = new Input($data);
        $note = $in->str('note', 1000, false, 'Catatan');
        // The photos the employee saw on the screen. They were sent before; here they are only checked.
        $shown = array_values(array_unique(array_map(static fn (mixed $x): int => is_numeric($x) ? (int) $x : 0, $in->list('photo_ids', false, 1000, 'Foto'))));
        $in->done();
        $c = $this->writable($kind);
        // The same person pressing Kirim again (double tap, answer lost on the way) gets the same result.
        if ((int) $this->db->scalar("SELECT COUNT(*) FROM hr_store_reports WHERE outlet_id = ? AND kind = ? AND business_date = ? AND status = 'submitted' AND submitted_by = ?", [$c['outlet'], $kind, $c['date'], $this->actor->userId]) > 0) {
            return $this->current($kind);
        }

        $this->db->transaction(function () use ($kind, $c, $note, $shown): void {
            ['date' => $date, 'e' => $e, 'att' => $att] = $c;
            $report = $this->ensureDraft($kind, $c);
            $report = $this->db->one('SELECT * FROM hr_store_reports WHERE id = ? FOR UPDATE', [(int) $report['id']]) ?? $report;
            if ($report['status'] !== 'draft') {
                throw ApiException::conflict('Laporan ini sudah dikirim oleh ' . $report['submitted_by_name'] . '.', 'already_submitted');
            }
            if ($shown !== []) {
                $mine = array_map(static fn (array $x): int => (int) $x['id'], $this->db->all(
                    "SELECT p.id FROM hr_photos p JOIN hr_store_report_items i ON i.id = p.owner_id WHERE p.owner_type = 'report_item' AND p.deleted_at IS NULL AND i.report_id = ?", [(int) $report['id']]
                ));
                if (array_diff($shown, $mine) !== []) {
                    throw ApiException::conflict('Foto di laporan ini sudah berubah. Periksa lagi, lalu kirim ulang.', 'photos_changed');
                }
            }
            $missing = $this->missing($report);
            $overrideId = null;
            if ($missing !== []) {
                $ov = $e !== null ? $this->db->one(
                    "SELECT id FROM hr_overrides WHERE employee_id = ? AND work_date = ? AND override_type = 'report_incomplete' ORDER BY id DESC LIMIT 1",
                    [(int) $e['id'], $date]
                ) : null;
                if ($ov === null) {
                    throw new ApiException(422, 'report_incomplete', 'Laporan belum lengkap: ' . count($missing) . ' tugas wajib belum selesai.', ['missing' => $missing]);
                }
                $overrideId = (int) $ov['id'];
            }
            $this->db->run(
                "UPDATE hr_store_reports SET status = 'submitted', submitted_by = ?, submitted_by_name = ?, submitted_at = UTC_TIMESTAMP(), note = ?, attendance_id = ?, incomplete_override_id = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $note, $att['id'] ?? null, $overrideId, (int) $report['id']]
            );
            $this->audit->record('report.' . $kind . '_submitted', 'store_report', (int) $report['id'], Checklists::KINDS[$kind] . ' ' . $date, [
                'missing' => $missing, 'override_id' => $overrideId, 'note' => $note,
            ]);
        });

        return $this->current($kind);
    }

    /** Admin puts a submitted report back to draft (e.g. wrong photo). Always with a reason. */
    public function reopen(int $id, array $data): array
    {
        $this->actor->require('override', 'Hanya Owner/Admin yang dapat membuka kembali laporan.');
        $in = new Input($data);
        $reason = $in->str('reason', 500, true, 'Alasan');
        $in->done();
        $this->db->transaction(function () use ($id, $reason): void {
            $r = $this->db->one('SELECT * FROM hr_store_reports WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Laporan tidak ditemukan.');
            Outlet::check($r['outlet_id'], 'Laporan tidak ditemukan.');
            if ($r['status'] !== 'submitted') {
                throw ApiException::conflict('Laporan ini belum dikirim.', 'not_submitted');
            }
            $this->db->run("UPDATE hr_store_reports SET status = 'draft', submitted_by = NULL, submitted_by_name = NULL, submitted_at = NULL WHERE id = ?", [$id]);
            $this->audit->record('report.reopened', 'store_report', $id, Checklists::KINDS[$r['kind']] . ' ' . $r['business_date'], [
                'reason' => $reason, 'before' => ['status' => 'submitted', 'submitted_by' => $r['submitted_by_name'], 'submitted_at' => $r['submitted_at']], 'after' => ['status' => 'draft'],
            ]);
        });

        return $this->get($id);
    }

    public function get(int $id): array
    {
        $r = $this->db->one('SELECT * FROM hr_store_reports WHERE id = ?', [$id]) ?? throw ApiException::notFound('Laporan tidak ditemukan.');
        if (!$this->actor->can('hr.view') && !$this->actor->can('reports.submit')) {
            throw ApiException::notFound('Laporan tidak ditemukan.');
        }
        Outlet::check($r['outlet_id'], 'Laporan tidak ditemukan.');
        // Staff read finished reports here; the one still being filled in is only reached through its step.
        if (!$this->actor->can('hr.view') && $r['status'] === 'draft') {
            throw ApiException::notFound('Laporan ini belum dikirim.');
        }

        return $this->detail($r);
    }

    public function list(?string $kind, ?string $from, ?string $to, int $limit, int $offset, int $page): array
    {
        if (!$this->actor->can('hr.view') && !$this->actor->can('reports.submit')) {
            throw ApiException::forbidden('Anda tidak memiliki izin melihat laporan.', 'permission_denied');
        }
        $where = [Outlet::sql('r.outlet_id')];
        $params = [];
        if (!$this->actor->can('hr.view')) {
            $where[] = "r.status = 'submitted'";
        }
        if ($kind !== null && isset(Checklists::KINDS[$kind])) {
            $where[] = 'r.kind = ?';
            $params[] = $kind;
        }
        if ($from !== null && $to !== null) {
            $where[] = 'r.business_date BETWEEN ? AND ?';
            array_push($params, $from, $to);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $today = Support::today();
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM hr_store_reports r $sql", $params);
        $rows = $this->db->all(
            "SELECT r.*, (SELECT COUNT(*) FROM hr_store_report_items i WHERE i.report_id = r.id) AS n_total,
                    (SELECT COUNT(*) FROM hr_store_report_items i WHERE i.report_id = r.id AND i.checked = 1) AS n_done
             FROM hr_store_reports r $sql ORDER BY r.business_date DESC, r.kind LIMIT $limit OFFSET $offset",
            $params
        );

        return ['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'kind' => $r['kind'], 'label' => Checklists::KINDS[$r['kind']], 'business_date' => $r['business_date'], 'outlet_name' => Outlet::name($r['outlet_id']),
            'status' => $r['status'], 'late' => $r['status'] === 'draft' && $r['business_date'] < $today, 'submitted_by_name' => $r['submitted_by_name'], 'submitted_at' => $r['submitted_at'],
            'created_by_name' => $r['created_by_name'], 'incomplete' => $r['incomplete_override_id'] !== null,
            'progress' => ['done' => (int) $r['n_done'], 'total' => (int) $r['n_total']],
        ], $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    // ------------------------------------------------------------------ internals

    private function ensureDraft(string $kind, array $c): array
    {
        ['date' => $date, 'outlet' => $outletId, 'att' => $att] = $c;
        $sql = 'SELECT * FROM hr_store_reports WHERE outlet_id = ? AND kind = ? AND business_date = ?';
        $r = $this->db->one($sql, [$outletId, $kind, $date]);
        if ($r === null) {
            try {
                $id = $this->db->insert(
                    'INSERT INTO hr_store_reports (outlet_id, kind, business_date, status, created_by, created_by_name, attendance_id) VALUES (?, ?, ?, \'draft\', ?, ?, ?)',
                    [$outletId, $kind, $date, $this->actor->userId, $this->actor->name, $att['id'] ?? null]
                );
                foreach (TaskSchedule::due($this->db, $kind, $outletId, $date) as $n => $i) {
                    $this->db->insert(
                        'INSERT INTO hr_store_report_items (report_id, checklist_item_id, positions, due_date, category, title, description, instructions, is_required, photo_required, photo_min, example_photo_id, sort_order)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$id, $i['id'], $i['positions'], $i['due_date'], $i['category'], $i['title'], $i['description'], $i['instructions'], $i['is_required'], $i['photo_required'], $i['photo_min'], $i['example_photo_id'], ($n + 1) * 10]
                    );
                }
                $this->audit->record('report.' . $kind . '_started', 'store_report', $id, Checklists::KINDS[$kind] . ' ' . $date);
            } catch (\PDOException $e) {
                if (!Db::isDuplicateKey($e)) {
                    throw $e;
                }
            }
            $r = $this->db->one($sql . ' LOCK IN SHARE MODE', [$outletId, $kind, $date]) ?? throw new \LogicException('report missing');
        }
        if ($r['status'] !== 'draft') {
            throw ApiException::conflict('Laporan ' . mb_strtolower(Checklists::KINDS[$kind]) . ' hari ini sudah dikirim oleh ' . $r['submitted_by_name'] . '.', 'already_submitted');
        }

        return $r;
    }

    /** One task of the report that this person may fill in. */
    private function task(array $report, int $checklistItemId, array $c, bool $lock = false): array
    {
        $item = $this->db->one('SELECT * FROM hr_store_report_items WHERE report_id = ? AND checklist_item_id = ?' . ($lock ? ' FOR UPDATE' : ''), [(int) $report['id'], $checklistItemId]);
        if ($item === null || (!$c['admin'] && !TaskSchedule::isFor($item, $c['position']))) {
            throw ApiException::notFound('Tugas ini tidak ada di laporan Anda hari ini.');
        }

        return $item;
    }

    /** @return list<array{item_id: int, title: string, reason: string}> */
    private function missing(array $report): array
    {
        $items = $this->db->all('SELECT * FROM hr_store_report_items WHERE report_id = ? ORDER BY sort_order, id', [(int) $report['id']]);
        $photos = Photos::forOwners($this->db, 'report_item', array_map(static fn (array $i): int => (int) $i['id'], $items));
        $onDuty = null;
        $out = [];
        foreach ($items as $i) {
            $groups = TaskSchedule::positions($i);
            if ($groups !== []) {
                $onDuty ??= array_map(static fn (array $x): ?string => $x['position'], $this->db->all(
                    'SELECT e.position FROM hr_attendance a JOIN hr_employees e ON e.id = a.employee_id WHERE a.outlet_id = ? AND a.work_date = ?',
                    [(int) $report['outlet_id'], (string) $report['business_date']]
                ));
                if (array_filter($onDuty, static fn (?string $p): bool => TaskSchedule::isFor($i, $p)) === []) {
                    continue; // nobody of this group works today
                }
            }
            $reasons = [];
            if ((bool) $i['is_required'] && !(bool) $i['checked']) {
                $reasons[] = 'belum dicentang';
            }
            $need = (bool) $i['photo_required'] ? max(1, (int) $i['photo_min']) : 0;
            $have = count($photos[(int) $i['id']] ?? []);
            if ($need > 0 && ((bool) $i['is_required'] || (bool) $i['checked']) && $have < $need) {
                $reasons[] = "foto kurang ($have dari $need)";
            }
            if ($reasons !== []) {
                $out[] = ['item_id' => (int) $i['checklist_item_id'], 'title' => (string) $i['title'], 'reason' => implode(', ', $reasons), 'for' => $groups === [] ? null : implode(', ', $groups)];
            }
        }

        return $out;
    }

    /** @param string|null $position only the tasks for everyone and for this group; null = all tasks */
    private function detail(array $r, ?string $position = null): array
    {
        $items = $this->db->all('SELECT * FROM hr_store_report_items WHERE report_id = ? ORDER BY sort_order, id', [(int) $r['id']]);
        if ($position !== null) {
            $items = array_values(array_filter($items, static fn (array $i): bool => TaskSchedule::isFor($i, $position)));
        }
        $photos = Photos::forOwners($this->db, 'report_item', array_map(static fn (array $i): int => (int) $i['id'], $items));
        // While the report is open the employee also sees when a repeating task comes back; a sent report stays as it was.
        $plans = [];
        $ids = array_map(static fn (array $i): int => (int) $i['checklist_item_id'], $items);
        if ($r['status'] === 'draft' && $ids !== []) {
            foreach ($this->db->all('SELECT * FROM hr_checklist_items WHERE id IN (' . implode(',', $ids) . ')') as $p) {
                $plans[(int) $p['id']] = $p;
            }
        }
        $rows = array_map(static fn (array $i): array => self::itemRow($i, $photos[(int) $i['id']] ?? [], (string) $r['business_date'], $plans[(int) $i['checklist_item_id']] ?? null), $items);

        return [
            'id' => (int) $r['id'],
            'kind' => $r['kind'],
            'label' => Checklists::KINDS[$r['kind']],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'business_date' => $r['business_date'],
            'status' => $r['status'],
            'late' => $r['status'] === 'draft' && $r['business_date'] < Support::today(),
            'created_by_name' => $r['created_by_name'],
            'submitted_by_name' => $r['submitted_by_name'],
            'submitted_at' => $r['submitted_at'],
            'note' => $r['note'],
            'incomplete' => $r['incomplete_override_id'] !== null,
            'items' => $rows,
            'missing' => $r['status'] === 'draft' ? $this->missing($r) : [],
            'progress' => ['done' => count(array_filter($rows, static fn (array $x): bool => $x['checked'])), 'total' => count($rows)],
        ];
    }

    /** @param array|null $plan the task as it is set now, for "Setiap 3 hari · berikutnya …" */
    private static function itemRow(array $i, array $photos, string $date, ?array $plan = null): array
    {
        $need = (bool) $i['photo_required'] ? max(1, (int) $i['photo_min']) : 0;
        $repeats = $plan !== null && ($plan['freq'] ?? 'daily') !== 'daily' && (bool) ($plan['is_active'] ?? true);

        return [
            'report_item_id' => $i['id'] !== null ? (int) $i['id'] : null,
            'item_id' => (int) $i['checklist_item_id'],
            'category' => $i['category'],
            'title' => $i['title'],
            'description' => $i['description'],
            'instructions' => $i['instructions'],
            'is_required' => (bool) $i['is_required'],
            'photo_required' => (bool) $i['photo_required'],
            'photos_needed' => $need,
            'example_photo' => $i['example_photo_id'] !== null ? 'photos/' . (int) $i['example_photo_id'] : null,
            'for' => TaskSchedule::positions($i),
            'due_date' => $i['due_date'] ?? null,
            // A task of an earlier day that nobody has done yet.
            'late' => ($i['due_date'] ?? null) !== null && $i['due_date'] < $date,
            'repeat' => $repeats ? TaskSchedule::label($plan) : null,
            'next_due' => $repeats ? TaskSchedule::nextDue($plan, Outlet::addDays($date, 1)) : null,
            'checked' => (bool) $i['checked'],
            'note' => $i['note'],
            'checked_by_name' => $i['checked_by_name'],
            'checked_at' => $i['checked_at'],
            'photos' => $photos,
        ];
    }
}
