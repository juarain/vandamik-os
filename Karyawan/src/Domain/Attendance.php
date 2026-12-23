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
 * Clock in / clock out. The time is ALWAYS the server's clock (UTC), never the phone's,
 * so changing the time on a device changes nothing.
 *
 * Clocking in/out yourself follows the Owner's rules (Settings): only inside the radius of the store
 * (GPS of the phone, distance worked out here), only from N minutes before the scheduled start until the
 * scheduled end, and with a selfie from the live camera. An Admin can lift the place and time rule for
 * one day with the override "attendance_exception".
 *
 * Clocking in starts step 1 of opening the store; clocking out is the last step of closing it (Flow). An earlier
 * session that is still open has to be closed first. The outlet of an attendance is the outlet it was started in.
 *
 * Lateness: arriving later than the scheduled start + tolerance = late; the late minutes
 * are counted from the scheduled start. Overtime (only when switched on for the employee):
 * minutes after the scheduled end, counted when they exceed the employee's threshold.
 */
final class Attendance
{
    /** A selfie must be taken for this attendance, not hours before it. */
    private const PHOTO_MINUTES = 30;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly array $settings,
        private readonly string $ip = '',
    ) {
    }

    public static function row(array $a): array
    {
        return [
            'id' => (int) $a['id'],
            'employee_id' => (int) $a['employee_id'],
            'employee_name' => $a['full_name'] ?? null,
            'outlet_id' => (int) $a['outlet_id'],
            'outlet_name' => Outlet::name($a['outlet_id']),
            'work_date' => (string) $a['work_date'],
            'scheduled' => (bool) $a['scheduled'],
            'sched_start' => $a['sched_start'],
            'sched_end' => $a['sched_end'],
            'opening_duty' => (bool) $a['opening_duty'],
            'closing_duty' => (bool) $a['closing_duty'],
            'clock_in_at' => (string) $a['clock_in_at'],
            'clock_out_at' => $a['clock_out_at'],
            'status' => (string) $a['status'],
            'status_in' => (string) $a['status_in'],
            'late_minutes' => (int) $a['late_minutes'],
            'worked_minutes' => $a['worked_minutes'] !== null ? (int) $a['worked_minutes'] : null,
            'overtime_minutes' => (int) $a['overtime_minutes'],
            'early_leave_minutes' => (int) $a['early_leave_minutes'],
            'note_in' => $a['note_in'],
            'note_out' => $a['note_out'],
            'clock_in_source' => $a['clock_in_source'],
            'clock_out_source' => $a['clock_out_source'],
            'in' => self::evidence($a, 'in'),
            'out' => self::evidence($a, 'out'),
        ];
    }

    /** Photo and place of one clock-in/out. */
    private static function evidence(array $a, string $side): array
    {
        $num = static fn (string $k): ?int => isset($a["{$side}_$k"]) ? (int) $a["{$side}_$k"] : null;

        return [
            'photo' => $num('photo_id') !== null ? 'photos/' . $num('photo_id') : null,
            'photo_live' => $num('photo_live') !== null ? $num('photo_live') === 1 : null,
            'distance_m' => $num('distance_m'),
            'accuracy_m' => $num('accuracy_m'),
            'lat' => $a["{$side}_lat"] ?? null,
            'lng' => $a["{$side}_lng"] ?? null,
        ];
    }

    // ------------------------------------------------------------------ rules: when and where

    /**
     * May this employee clock in now (time rule only)? Also decides which business date it belongs to.
     *
     * @return array{ok: bool, code: ?string, message: ?string, work_date: string, opens_at: ?string, closes_at: ?string}
     */
    public static function window(Db $db, array $e, array $settings, ?string $nowUtc = null): array
    {
        $now = $nowUtc ?? Support::nowUtc();
        $id = (int) $e['id'];
        $early = (int) $settings['clock_in_early_minutes'];
        $today = Support::today();
        $open = static fn (array $s): string => gmdate('Y-m-d H:i:s', strtotime($s['start'] . ' UTC') - $early * 60);
        $date = $today;
        $sched = Schedule::one($db, $id, $today);
        // An overnight shift that started yesterday still belongs to yesterday ...
        $yesterday = Outlet::addDays($today, -1);
        $ys = Schedule::one($db, $id, $yesterday);
        if ($ys['scheduled'] && $ys['overnight'] && $now < (string) $ys['end']
            && (int) $db->scalar('SELECT COUNT(*) FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [$id, $yesterday]) === 0) {
            [$date, $sched] = [$yesterday, $ys];
        } elseif (!$sched['scheduled'] || $now > (string) $sched['end']) {
            // ... and a shift that starts just after midnight may be opened before midnight.
            $tomorrow = Outlet::addDays($today, 1);
            $ts = Schedule::one($db, $id, $tomorrow);
            if ($ts['scheduled'] && $now >= $open($ts)) {
                [$date, $sched] = [$tomorrow, $ts];
            }
        }
        $out = ['ok' => true, 'code' => null, 'message' => null, 'work_date' => $date,
            'opens_at' => $sched['scheduled'] ? $open($sched) : null, 'closes_at' => $sched['end']];
        if (!$settings['clock_in_schedule_only'] || Overrides::has($db, $id, $date, 'attendance_exception')) {
            return $out;
        }
        $hm = static fn (string $utc): string => (new \DateTimeImmutable($utc . ' UTC'))->setTimezone(Support::timezone())->format('H.i');
        if (!$sched['scheduled']) {
            return ['ok' => false, 'code' => 'not_scheduled', 'message' => 'Anda tidak punya jadwal kerja hari ini. Bila seharusnya masuk, minta Admin mengatur jadwal Anda.'] + $out;
        }
        if ($now < $out['opens_at']) {
            return ['ok' => false, 'code' => 'too_early', 'message' => 'Belum waktunya absen. Absen masuk dibuka pukul ' . $hm((string) $out['opens_at']) . ' (jam kerja mulai pukul ' . $hm((string) $sched['start']) . ').'] + $out;
        }
        if ($now > (string) $sched['end']) {
            return ['ok' => false, 'code' => 'too_late', 'message' => 'Jam kerja Anda hari ini sudah selesai pukul ' . $hm((string) $sched['end']) . '. Bila Anda tetap bekerja, minta Admin mencatat absen Anda.'] + $out;
        }

        return $out;
    }

    /** Metres between two points (haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return (int) round(2 * 6371000.0 * asin(min(1.0, sqrt($a))));
    }

    /** @return array{lat: float, lng: float, accuracy: int}|null position sent by the phone */
    private static function geo(array $data): ?array
    {
        $lat = $data['lat'] ?? null;
        $lng = $data['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return null;
        }
        $acc = $data['accuracy'] ?? null;

        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'accuracy' => is_numeric($acc) ? (int) min(1000000, max(0, round((float) $acc))) : 1000000];
    }

    /** Is this position allowed? @return array{ok: bool, code: ?string, message: ?string, distance_m: ?int, radius_m: int} */
    private function place(?array $geo): array
    {
        $s = $this->settings;
        $radius = (int) $s['location_radius_m'];
        $known = $s['location_lat'] !== null && $s['location_lng'] !== null;
        $distance = $geo !== null && $known ? self::distance($geo['lat'], $geo['lng'], (float) $s['location_lat'], (float) $s['location_lng']) : null;
        $out = ['ok' => true, 'code' => null, 'message' => null, 'distance_m' => $distance, 'radius_m' => $radius];
        if (!$s['location_enabled'] || !$known) {
            return $out;
        }
        if ($geo === null) {
            return ['ok' => false, 'code' => 'location_required', 'message' => 'Lokasi HP belum terbaca. Nyalakan Lokasi (GPS) di HP, lalu izinkan aplikasi ini memakai lokasi.'] + $out;
        }
        $m = static fn (int $v): string => $v >= 1000 ? number_format($v / 1000, 1, ',', '.') . ' km' : $v . ' meter';
        $vague = ['ok' => false, 'code' => 'gps_inaccurate', 'message' => 'GPS HP belum tepat. Tunggu sebentar di tempat terbuka, lalu coba lagi.'] + $out;
        if ($distance > $radius) {
            return $distance - $geo['accuracy'] <= $radius ? $vague
                : ['ok' => false, 'code' => 'outside_location', 'message' => 'Anda berada sekitar ' . $m((int) $distance) . ' dari toko. Absen hanya bisa paling jauh ' . $m($radius) . ' dari toko.'] + $out;
        }

        return $geo['accuracy'] > max(150, $radius) ? $vague : $out;
    }

    /** The phone asks this before opening the camera, so nobody takes a photo for nothing. */
    public function checkLocation(array $data): array
    {
        $e = $this->me();
        $p = $this->place(self::geo($data));
        $att = Flow::openAttendance($this->db, (int) $e['id']);
        $date = $att['work_date'] ?? self::window($this->db, $e, $this->settings)['work_date'];
        if (!$p['ok'] && Overrides::has($this->db, (int) $e['id'], (string) $date, 'attendance_exception')) {
            return ['ok' => true, 'code' => null, 'message' => 'Admin mengizinkan Anda absen di luar lokasi hari ini.'] + $p;
        }

        return $p;
    }

    /** Place + photo rule for one clock-in/out; throws when not allowed. */
    private function prove(array $e, string $workDate, array $data, bool $photo): array
    {
        $geo = self::geo($data);
        $p = $this->place($geo);
        if (!$p['ok'] && !Overrides::has($this->db, (int) $e['id'], $workDate, 'attendance_exception')) {
            throw ApiException::conflict((string) $p['message'], (string) $p['code']);
        }
        if (!$photo && $this->settings['attendance_photo_required']) {
            throw ApiException::conflict('Ambil foto wajah dulu untuk absen.', 'photo_required');
        }

        return [
            'lat' => $geo !== null ? number_format($geo['lat'], 6, '.', '') : null,
            'lng' => $geo !== null ? number_format($geo['lng'], 6, '.', '') : null,
            'accuracy_m' => $geo['accuracy'] ?? null,
            'distance_m' => $p['distance_m'],
        ];
    }

    /**
     * The selfie was normally sent while the employee was still looking at it (photo_id); it may also come along here.
     * @param 'in'|'out' $side
     */
    private function saveProof(int $attendanceId, string $side, array $proof, ?int $stagedId, ?array $file, ?Photos $photos, bool $live): void
    {
        $photoId = null;
        if ($photos !== null && $stagedId !== null) {
            $live = (bool) $photos->claim($stagedId, 'attendance', 'attendance_' . $side, $attendanceId, self::PHOTO_MINUTES)['is_live'];
            $photoId = $stagedId;
        } elseif ($photos !== null && $file !== null) {
            $photoId = (int) $photos->store($file, 'attendance_' . $side, $attendanceId, $live, 1080)['id'];
        }
        $this->db->run(
            "UPDATE hr_attendance SET {$side}_lat = ?, {$side}_lng = ?, {$side}_accuracy_m = ?, {$side}_distance_m = ?, {$side}_photo_id = ?, {$side}_photo_live = ? WHERE id = ?",
            [$proof['lat'], $proof['lng'], $proof['accuracy_m'], $proof['distance_m'], $photoId, $photoId !== null ? (int) $live : null, $attendanceId]
        );
    }

    private function me(): array
    {
        $this->actor->require('self.work', 'Akun Owner/Admin hanya untuk mengatur aplikasi, tidak memakai absensi.');
        $e = Employees::byUser($this->db, $this->actor->userId);
        if ($e === null) {
            throw ApiException::conflict('Akun Anda belum terdaftar sebagai karyawan. Minta Admin menambahkan Anda di menu Karyawan.', 'not_employee');
        }
        if ($e['status'] !== 'active') {
            throw ApiException::forbidden('Data karyawan Anda sedang nonaktif. Hubungi Admin.', 'employee_inactive');
        }

        return $e;
    }

    // ------------------------------------------------------------------ self service

    public function clockIn(array $data, ?array $file = null, ?Photos $photos = null): array
    {
        $e = $this->me();
        $in = new Input($data);
        $note = $in->str('note', 255, false, 'Catatan');
        $staged = $in->int('photo_id', false, 1, PHP_INT_MAX, 'Foto');
        $in->done();
        $now = Support::nowUtc();
        $live = filter_var($data['photo_live'] ?? false, FILTER_VALIDATE_BOOL);
        $window = self::window($this->db, $e, $this->settings, $now);
        $workDate = $window['work_date'];

        $id = $this->db->transaction(function () use ($e, $note, $now, $workDate, $window, $data, $staged, $file, $photos, $live): int {
            // Lock the employee row: two taps at once cannot create two attendances.
            $this->db->one('SELECT id FROM hr_employees WHERE id = ? FOR UPDATE', [(int) $e['id']]);
            $other = Flow::openAttendance($this->db, (int) $e['id']);
            if ($other !== null && $other['work_date'] !== $workDate && !Overrides::has($this->db, (int) $e['id'], $workDate, 'new_session')) {
                throw ApiException::conflict('Sesi kerja tanggal ' . $other['work_date'] . ' belum selesai. Selesaikan tutup toko dan absen pulang dulu. Bila lupa absen pulang, minta Admin menutupnya.', 'previous_open');
            }
            $existing = $this->db->one('SELECT * FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [(int) $e['id'], $workDate]);
            if ($existing !== null) {
                throw $existing['status'] === 'open'
                    ? ApiException::conflict('Anda sudah absen masuk hari ini.', 'already_clocked_in')
                    : ApiException::conflict('Anda sudah absen pulang hari ini. Absen masuk lagi hanya bisa dicatat Admin.', 'already_clocked_out');
            }
            if (!$window['ok']) {
                throw ApiException::conflict((string) $window['message'], (string) $window['code']);
            }
            $proof = $this->prove($e, $workDate, $data, $staged !== null || $file !== null);
            $id = $this->insertAttendance($e, $workDate, $now, $note, 'self');
            $this->saveProof($id, 'in', $proof, $staged, $file, $photos, $live);
            $a = $this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$id]);
            $this->audit->record('attendance.clock_in', 'attendance', $id, (string) $e['full_name'], [
                'work_date' => $workDate, 'at' => $now, 'status' => $a['status_in'], 'late_minutes' => (int) $a['late_minutes'], 'distance_m' => $proof['distance_m'],
            ]);

            return $id;
        });

        return self::row($this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$id]) ?? []);
    }

    public function clockOut(array $data, ?array $file = null, ?Photos $photos = null): array
    {
        $e = $this->me();
        $in = new Input($data);
        $note = $in->str('note', 255, false, 'Catatan');
        $staged = $in->int('photo_id', false, 1, PHP_INT_MAX, 'Foto');
        $in->done();
        $live = filter_var($data['photo_live'] ?? false, FILTER_VALIDATE_BOOL);

        $id = $this->db->transaction(function () use ($e, $note, $data, $staged, $file, $photos, $live): int {
            $this->db->one('SELECT id FROM hr_employees WHERE id = ? FOR UPDATE', [(int) $e['id']]);
            $att = Flow::openAttendance($this->db, (int) $e['id']) ?? throw ApiException::conflict('Anda belum absen masuk.', 'not_clocked_in');
            $blockers = Flow::clockOutBlockers($this->db, $e, $att);
            if ($blockers !== []) {
                throw new ApiException(409, 'clock_out_blocked', 'Belum bisa absen pulang: ' . implode(' ', array_column($blockers, 'message')), ['blockers' => $blockers]);
            }
            $proof = $this->prove($e, (string) $att['work_date'], $data, $staged !== null || $file !== null);
            $now = Support::nowUtc();
            $this->close($att, $e, $now, $note, 'self');
            $this->saveProof((int) $att['id'], 'out', $proof, $staged, $file, $photos, $live);
            $a = $this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [(int) $att['id']]);
            $this->audit->record('attendance.clock_out', 'attendance', (int) $att['id'], (string) $e['full_name'], [
                'work_date' => $att['work_date'], 'at' => $now, 'worked_minutes' => (int) $a['worked_minutes'], 'overtime_minutes' => (int) $a['overtime_minutes'], 'distance_m' => $proof['distance_m'],
            ]);

            return (int) $att['id'];
        });

        return self::row($this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$id]) ?? []);
    }

    // ------------------------------------------------------------------ admin (always an override with a reason)

    public function adminClockIn(array $data): array
    {
        $this->actor->require('override', 'Hanya Owner/Admin yang dapat mencatat absensi karyawan.');
        $in = new Input($data);
        $employeeId = $in->int('employee_id', true, 1, 2147483647, 'Karyawan');
        $reason = $in->str('reason', 500, true, 'Alasan');
        $at = $this->localToUtc($in, 'clock_in_at', 'Jam masuk') ?? Support::nowUtc();
        $in->done();
        Outlet::id();
        $e = (new Employees($this->db, $this->actor, $this->audit))->find((int) $employeeId);
        if ($e['status'] !== 'active') {
            throw ApiException::conflict('Karyawan ini nonaktif.', 'employee_inactive');
        }
        if (isset(Employees::managers($this->db)[(int) $e['user_id']])) {
            throw ApiException::conflict('Akun Owner/Admin tidak memakai absensi.', 'manager_account');
        }
        $workDate = Outlet::businessDate($at);

        $id = $this->db->transaction(function () use ($e, $at, $workDate, $reason): int {
            $this->db->one('SELECT id FROM hr_employees WHERE id = ? FOR UPDATE', [(int) $e['id']]);
            if ((int) $this->db->scalar('SELECT COUNT(*) FROM hr_attendance WHERE employee_id = ? AND work_date = ?', [(int) $e['id'], $workDate]) > 0) {
                throw ApiException::conflict('Karyawan ini sudah punya absensi pada ' . $workDate . '. Gunakan koreksi jam.', 'attendance_exists');
            }
            $other = Flow::openAttendance($this->db, (int) $e['id']);
            if ($other !== null) {
                throw ApiException::conflict('Absensi tanggal ' . $other['work_date'] . ' masih terbuka. Tutup dulu.', 'previous_open');
            }
            $before = Flow::summary($this->db, $e, $workDate);
            $id = $this->insertAttendance($e, $workDate, $at, null, 'admin');
            (new Overrides($this->db, $this->actor, $this->audit))->record((int) $e['id'], $workDate, 'manual_clock_in', $reason, $before, ['clock_in_at' => $at, 'attendance_id' => $id]);

            return $id;
        });

        return self::row($this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$id]) ?? []);
    }

    public function adminClockOut(int $attendanceId, array $data): array
    {
        $this->actor->require('override', 'Hanya Owner/Admin yang dapat menutup absensi karyawan.');

        return $this->inOwnOutlet($attendanceId, fn (): array => $this->forceClockOut($attendanceId, $data));
    }

    private function forceClockOut(int $attendanceId, array $data): array
    {
        $in = new Input($data);
        $reason = $in->str('reason', 500, true, 'Alasan');
        $at = $this->localToUtc($in, 'clock_out_at', 'Jam pulang') ?? Support::nowUtc();
        $in->done();

        $this->db->transaction(function () use ($attendanceId, $at, $reason): void {
            $att = $this->locked($attendanceId);
            if ($att['status'] !== 'open') {
                throw ApiException::conflict('Absensi ini sudah ditutup. Gunakan koreksi jam.', 'already_closed');
            }
            if ($at < $att['clock_in_at']) {
                throw ApiException::validation(['clock_out_at' => 'Jam pulang tidak boleh sebelum jam masuk.']);
            }
            $e = $this->db->one('SELECT * FROM hr_employees WHERE id = ?', [(int) $att['employee_id']]) ?? [];
            $before = Flow::summary($this->db, $e, (string) $att['work_date']) + ['blockers' => array_column(Flow::clockOutBlockers($this->db, $e, $att), 'code')];
            $this->close($att, $e, $at, null, 'admin');
            (new Overrides($this->db, $this->actor, $this->audit))->record((int) $e['id'], (string) $att['work_date'], 'force_clock_out', $reason, $before, ['clock_out_at' => $at]);
        });

        return self::row($this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$attendanceId]) ?? []);
    }

    /** Corrects clock-in and/or clock-out time; late/worked/overtime are recalculated. */
    public function edit(int $attendanceId, array $data): array
    {
        $this->actor->require('override', 'Hanya Owner/Admin yang dapat mengoreksi absensi.');

        return $this->inOwnOutlet($attendanceId, fn (): array => $this->correct($attendanceId, $data));
    }

    private function correct(int $attendanceId, array $data): array
    {
        $in = new Input($data);
        $reason = $in->str('reason', 500, true, 'Alasan');
        $newIn = $this->localToUtc($in, 'clock_in_at', 'Jam masuk');
        $newOut = $this->localToUtc($in, 'clock_out_at', 'Jam pulang');
        $in->done();
        if ($newIn === null && $newOut === null) {
            throw ApiException::validation(['clock_in_at' => 'Isi jam masuk atau jam pulang yang benar.']);
        }

        $this->db->transaction(function () use ($attendanceId, $newIn, $newOut, $reason): void {
            $att = $this->locked($attendanceId);
            $e = $this->db->one('SELECT * FROM hr_employees WHERE id = ?', [(int) $att['employee_id']]) ?? [];
            $in = $newIn ?? (string) $att['clock_in_at'];
            $out = $newOut ?? $att['clock_out_at'];
            if ($newOut !== null && $att['status'] === 'open') {
                throw ApiException::conflict('Absensi ini belum ditutup. Gunakan "Tutupkan absensi".', 'still_open');
            }
            if ($out !== null && $out < $in) {
                throw ApiException::validation(['clock_out_at' => 'Jam pulang tidak boleh sebelum jam masuk.']);
            }
            [$statusIn, $late] = $this->lateness($e, $att, $in);
            $before = ['clock_in_at' => $att['clock_in_at'], 'clock_out_at' => $att['clock_out_at'], 'late_minutes' => (int) $att['late_minutes'], 'worked_minutes' => $att['worked_minutes']];
            $this->db->run('UPDATE hr_attendance SET clock_in_at = ?, status_in = ?, late_minutes = ? WHERE id = ?', [$in, $statusIn, $late, $attendanceId]);
            if ($out !== null) {
                $this->close(array_merge($att, ['clock_in_at' => $in]), $e, (string) $out, $att['note_out'], (string) ($att['clock_out_source'] ?? 'admin'), true);
            }
            $after = $this->db->one('SELECT clock_in_at, clock_out_at, late_minutes, worked_minutes FROM hr_attendance WHERE id = ?', [$attendanceId]);
            (new Overrides($this->db, $this->actor, $this->audit))->record((int) $e['id'], (string) $att['work_date'], 'attendance_edit', $reason, $before, $after);
        });

        return self::row($this->db->one('SELECT * FROM hr_attendance WHERE id = ?', [$attendanceId]) ?? []);
    }

    // ------------------------------------------------------------------ history

    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $where = [];
        $params = [];
        if ($this->actor->can('hr.view')) {
            $where[] = Outlet::sql('a.outlet_id');
        }
        if (!$this->actor->can('hr.view')) {
            $this->actor->require('self.work', 'Anda tidak memiliki izin melihat absensi.');
            $where[] = 'a.user_id = ?';
            $params[] = $this->actor->userId;
        } elseif (!empty($f['employee_id'])) {
            $where[] = 'a.employee_id = ?';
            $params[] = (int) $f['employee_id'];
        }
        if (!empty($f['from']) && !empty($f['to'])) {
            $where[] = 'a.work_date BETWEEN ? AND ?';
            array_push($params, $f['from'], $f['to']);
        }
        if (in_array($f['status'] ?? null, ['late', 'on_time', 'unscheduled'], true)) {
            $where[] = 'a.status_in = ?';
            $params[] = $f['status'];
        } elseif (($f['status'] ?? null) === 'open') {
            $where[] = "a.status = 'open'";
        }
        $sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM hr_attendance a $sql", $params);
        $sum = $this->db->one("SELECT COUNT(*) AS days, COALESCE(SUM(a.worked_minutes), 0) AS worked, COALESCE(SUM(a.late_minutes), 0) AS late,
            SUM(a.status_in = 'late') AS late_count, COALESCE(SUM(a.overtime_minutes), 0) AS overtime FROM hr_attendance a $sql", $params) ?? [];
        $rows = $this->db->all("SELECT a.*, e.full_name FROM hr_attendance a JOIN hr_employees e ON e.id = a.employee_id $sql ORDER BY a.work_date DESC, a.clock_in_at DESC LIMIT $limit OFFSET $offset", $params);

        return [
            'items' => array_map([self::class, 'row'], $rows),
            'summary' => ['days' => (int) ($sum['days'] ?? 0), 'worked_minutes' => (int) ($sum['worked'] ?? 0), 'late_minutes' => (int) ($sum['late'] ?? 0),
                'late_count' => (int) ($sum['late_count'] ?? 0), 'overtime_minutes' => (int) ($sum['overtime'] ?? 0)],
            'total' => $total, 'page' => $page, 'per_page' => $limit,
        ];
    }

    // ------------------------------------------------------------------ internals

    /** Times are typed in the local time of the outlet where the work was done. */
    private function inOwnOutlet(int $attendanceId, callable $fn): array
    {
        $outletId = Outlet::check($this->db->scalar('SELECT outlet_id FROM hr_attendance WHERE id = ?', [$attendanceId]) ?: 0, 'Absensi tidak ditemukan.');

        return Outlet::within($outletId, $fn);
    }

    /** One attendance of the chosen outlet, locked. */
    private function locked(int $id): array
    {
        $att = $this->db->one('SELECT * FROM hr_attendance WHERE id = ? FOR UPDATE', [$id]);
        Outlet::check($att['outlet_id'] ?? 0, 'Absensi tidak ditemukan.');

        return $att ?? [];
    }

    private function insertAttendance(array $e, string $workDate, string $atUtc, ?string $note, string $source): int
    {
        $sched = Schedule::one($this->db, (int) $e['id'], $workDate);
        [$statusIn, $late] = $this->lateness($e, ['scheduled' => $sched['scheduled'] ? 1 : 0, 'sched_start' => $sched['start']], $atUtc);

        return $this->db->insert(
            'INSERT INTO hr_attendance (employee_id, user_id, outlet_id, work_date, scheduled, sched_start, sched_end, opening_duty, closing_duty,
               clock_in_at, status, status_in, late_minutes, note_in, clock_in_source, clock_in_ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'open\', ?, ?, ?, ?, ?)',
            [
                (int) $e['id'], (int) $e['user_id'], Outlet::id(), $workDate, (int) $sched['scheduled'], $sched['start'], $sched['end'],
                (int) ($sched['scheduled'] ? $sched['opening_duty'] : true), (int) ($sched['scheduled'] ? $sched['closing_duty'] : true),
                $atUtc, $statusIn, $late, $note, $source, $this->ip !== '' ? mb_substr($this->ip, 0, 45) : null,
            ]
        );
    }

    /** @return array{0: string, 1: int} [status_in, late_minutes] */
    private function lateness(array $e, array $att, string $inUtc): array
    {
        if (!(bool) $att['scheduled'] || $att['sched_start'] === null) {
            return ['unscheduled', 0];
        }
        $tolerance = $e['late_tolerance_minutes'] !== null ? (int) $e['late_tolerance_minutes'] : (int) $this->settings['late_tolerance_minutes'];
        $lateBy = Schedule::minutes((string) $att['sched_start'], $inUtc);

        return $lateBy > $tolerance ? ['late', $lateBy] : ['on_time', 0];
    }

    private function close(array $att, array $e, string $outUtc, ?string $note, string $source, bool $keepStatus = false): void
    {
        $worked = Schedule::minutes((string) $att['clock_in_at'], $outUtc);
        $overtime = 0;
        $early = 0;
        if ((bool) $att['scheduled'] && $att['sched_end'] !== null) {
            $extra = Schedule::minutes((string) $att['sched_end'], $outUtc);
            if ((bool) ($e['overtime_enabled'] ?? false) && $extra > (int) ($e['overtime_after_minutes'] ?? 0)) {
                $overtime = $extra;
            }
            $early = Schedule::minutes($outUtc, (string) $att['sched_end']);
        }
        $this->db->run(
            "UPDATE hr_attendance SET clock_out_at = ?, status = 'closed', worked_minutes = ?, overtime_minutes = ?, early_leave_minutes = ?,
               note_out = ?, clock_out_source = ?, clock_out_ip = COALESCE(?, clock_out_ip) WHERE id = ?",
            [$outUtc, $worked, $overtime, $early, $note, $source, $keepStatus ? null : ($this->ip !== '' ? mb_substr($this->ip, 0, 45) : null), (int) $att['id']]
        );
    }

    /** "2026-12-11T08:05" (local time from the admin's form) → UTC "Y-m-d H:i:s"; null if absent. */
    private function localToUtc(Input $in, string $key, string $label): ?string
    {
        $v = $in->raw($key);
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?$/', $v, $m) !== 1) {
            $in->error($key, $label . ' tidak valid.');

            return null;
        }
        try {
            $d = new \DateTimeImmutable($m[1] . ' ' . $m[2] . ':00', Support::timezone());
        } catch (\Exception) {
            $in->error($key, $label . ' tidak valid.');

            return null;
        }
        $utc = $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if ($utc > gmdate('Y-m-d H:i:s', time() + 300)) {
            $in->error($key, $label . ' tidak boleh di masa depan.');

            return null;
        }

        return $utc;
    }
}
