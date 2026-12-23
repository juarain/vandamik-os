<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Response;
use VanDamik\Karyawan\Core\Support;
use VanDamik\Karyawan\Core\Upload;

/**
 * Photos: report evidence, attendance selfies, proof of salary payments, Admin example photos, profile photos.
 * Stored outside the public folder with random names, re-encoded (strips hidden data),
 * and only served through the API after an access check.
 *
 * A photo is sent as soon as it is taken. When the record it belongs to does not exist yet (an attendance that
 * is not made yet, a new task, a payment) it waits as "staged": only its uploader can see, use or remove it, and
 * it is deleted after a day when nobody used it. Every upload carries a key made by the browser, so sending the
 * same photo again after a lost connection never stores it twice.
 */
final class Photos
{
    public const TYPES = ['report_item', 'checklist_example', 'employee', 'attendance_in', 'attendance_out', 'payment_proof'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly string $directory,
        private readonly int $maxBytes,
    ) {
    }

    /** Photos that may be sent before their record exists => what the uploader must be allowed to do. */
    public const STAGED = ['attendance' => 'self.work', 'checklist_example' => 'checklist.manage', 'payment_proof' => 'payroll.manage'];
    private const STAGED_HOURS = 24;
    private const MAX_STAGED = 30;

    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int}|null $file
     * @param bool|null $live true = taken with the live camera inside the app; null = not relevant
     */
    public function store(?array $file, string $ownerType, int $ownerId, ?bool $live = null, int $maxSide = 1600): array
    {
        return $this->insert($this->write($file, $maxSide), $ownerType, $ownerId, $live);
    }

    /** Checks the picture and puts it in the folder. This takes the time, so do it before a transaction. */
    public function write(?array $file, int $maxSide = 1600): string
    {
        if ($file === null) {
            throw ApiException::validation(['file' => 'Pilih atau ambil foto terlebih dahulu.']);
        }

        return Upload::storeImage($file, $this->directory, $this->maxBytes, $maxSide, true);
    }

    public function insert(string $name, string $ownerType, int $ownerId, ?bool $live = null, ?string $key = null, ?string $stagedFor = null): array
    {
        $id = $this->db->insert(
            'INSERT INTO hr_photos (outlet_id, owner_type, owner_id, file_name, size_bytes, is_live, upload_key, staged_for, uploaded_by, uploaded_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) Outlet::current()['id'], $ownerType, $ownerId, $name, (int) (@filesize($this->directory . '/' . $name) ?: 0), $live === null ? null : (int) $live,
                $key, $stagedFor, $this->actor->userId, $this->actor->name]
        );

        return self::row($this->db->one('SELECT * FROM hr_photos WHERE id = ?', [$id]) ?? []);
    }

    /** Throws away a file from write() that did not get a row. */
    public function forget(string $name): void
    {
        if (Upload::isSafeName($name)) {
            @unlink($this->directory . '/' . $name);
        }
    }

    // ------------------------------------------------------------------ sent once, also when it is sent again

    public static function key(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 40 || !Support::isUuidish($value)) {
            throw ApiException::validation(['upload_key' => 'Muat ulang halaman lalu ambil foto lagi.']);
        }

        return $value;
    }

    /** The photo this person already sent with this key, or null. A photo they removed meanwhile is not brought back. */
    public function sent(?string $key): ?array
    {
        $p = $key === null ? null : $this->db->one('SELECT * FROM hr_photos WHERE uploaded_by = ? AND upload_key = ?', [$this->actor->userId, $key]);
        if ($p !== null && $p['deleted_at'] !== null) {
            throw ApiException::conflict('Foto ini sudah dihapus.', 'photo_removed');
        }

        return $p;
    }

    // ------------------------------------------------------------------ photos that wait for their record

    public function stage(?array $file, string $purpose, ?string $key, ?bool $live): array
    {
        if (!isset(self::STAGED[$purpose])) {
            throw ApiException::validation(['purpose' => 'Jenis foto tidak dikenal.']);
        }
        $this->actor->require(self::STAGED[$purpose], 'Anda tidak memiliki izin mengunggah foto ini.');
        $old = $this->sent($key);
        if ($old !== null) {
            return self::row($old);
        }
        $this->cleanup();
        if ((int) $this->db->scalar("SELECT COUNT(*) FROM hr_photos WHERE owner_type = 'staged' AND owner_id = 0 AND uploaded_by = ?", [$this->actor->userId]) >= self::MAX_STAGED) {
            throw ApiException::conflict('Terlalu banyak foto yang belum dipakai. Coba lagi besok.', 'too_many_staged');
        }
        $name = $this->write($file, $purpose === 'attendance' ? 1080 : 1600);
        try {
            return $this->insert($name, 'staged', 0, $live, $key, $purpose);
        } catch (\PDOException $e) {
            $this->forget($name);
            $same = Db::isDuplicateKey($e) ? $this->sent($key) : null;

            return $same !== null ? self::row($same) : throw $e;
        }
    }

    /**
     * Ties a waiting photo to its record. Only the person who sent it can use it, only once, only for what it was
     * sent for. Call it inside the transaction that makes the record. @return array<string, mixed> the hr_photos row
     */
    public function claim(int $id, string $purpose, string $ownerType, int $ownerId, int $maxMinutes = self::STAGED_HOURS * 60): array
    {
        $p = $this->db->one("SELECT * FROM hr_photos WHERE id = ? AND uploaded_by = ? AND owner_type = 'staged' AND staged_for = ? AND deleted_at IS NULL FOR UPDATE", [$id, $this->actor->userId, $purpose]);
        if ($p === null || !Outlet::permits($p['outlet_id'])) {
            throw ApiException::conflict('Foto tidak ditemukan. Ambil foto lagi.', 'photo_unavailable');
        }
        if (strtotime($p['created_at'] . ' UTC') < time() - $maxMinutes * 60) {
            throw ApiException::conflict('Foto ini sudah terlalu lama. Ambil foto lagi.', 'photo_expired');
        }
        $this->db->run('UPDATE hr_photos SET owner_type = ?, owner_id = ?, outlet_id = ?, staged_for = NULL WHERE id = ?', [$ownerType, $ownerId, (int) Outlet::current()['id'], $id]);

        return $p;
    }

    /** The user took another photo or closed the form: a waiting photo is removed at once. */
    public function discard(int $id): array
    {
        $p = $this->db->one("SELECT * FROM hr_photos WHERE id = ? AND uploaded_by = ? AND owner_type = 'staged'", [$id, $this->actor->userId]);

        return ['removed' => $p !== null && $this->erase($p)];
    }

    /** Waiting photos nobody used within a day. A photo that belongs to a record is never touched. */
    public function cleanup(): void
    {
        foreach ($this->db->all("SELECT * FROM hr_photos WHERE owner_type = 'staged' AND owner_id = 0 AND created_at < ? LIMIT 50", [gmdate('Y-m-d H:i:s', time() - self::STAGED_HOURS * 3600)]) as $p) {
            $this->erase($p);
        }
    }

    private function erase(array $p): bool
    {
        // The condition decides, not the row read before: it may have been claimed in between.
        if ($this->db->run("DELETE FROM hr_photos WHERE id = ? AND owner_type = 'staged'", [(int) $p['id']]) !== 1) {
            return false;
        }
        $this->forget((string) $p['file_name']);

        return true;
    }

    /** Soft delete (the file stays for the audit trail until the owner record is gone). */
    public function softDelete(int $id): void
    {
        $this->db->run('UPDATE hr_photos SET deleted_at = UTC_TIMESTAMP() WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    public function serve(int $id, bool $thumb = false): Response
    {
        $p = $this->db->one('SELECT * FROM hr_photos WHERE id = ?', [$id]);
        if ($p === null || !$this->canSee($p)) {
            throw ApiException::notFound('Foto tidak ditemukan.');
        }
        $name = (string) $p['file_name'];
        $path = $this->directory . '/' . $name;
        if (!Upload::isSafeName($name) || !is_file($path)) {
            throw ApiException::notFound('File foto tidak ditemukan di server.', 'photo_missing');
        }

        return Response::file((string) file_get_contents($path), Upload::contentType($name))
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    private function canSee(array $p): bool
    {
        $a = $this->actor;
        $here = Outlet::permits($p['outlet_id']);
        $owner = (int) $p['owner_id'];

        return match ((string) $p['owner_type']) {
            // Examples are instructions for staff.
            'checklist_example' => true,
            'employee' => ($a->can('hr.view') && Employees::inReach($this->db, $owner)) || $this->isOwnEmployee($owner),
            // Store reports are store-level documentation: everyone who fills reports there may look at them.
            'report_item' => $here && ($a->can('hr.view') || $a->can('reports.submit')),
            // A selfie is seen by the Admin and the employee in it.
            'attendance_in', 'attendance_out' => ($here && $a->can('hr.view'))
                || (int) $this->db->scalar('SELECT COUNT(*) FROM hr_attendance WHERE id = ? AND user_id = ?', [$owner, $a->userId]) > 0,
            // Proof of a salary payment: who manages pay, and the employee who was paid.
            'payment_proof' => ($here && $a->can('payroll.manage'))
                || (int) $this->db->scalar('SELECT COUNT(*) FROM hr_payments p JOIN hr_employees e ON e.id = p.employee_id WHERE p.id = ? AND e.user_id = ?', [$owner, $a->userId]) > 0,
            'staged' => (int) $p['uploaded_by'] === $a->userId,
            default => false,
        };
    }

    private function isOwnEmployee(int $employeeId): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM hr_employees WHERE id = ? AND user_id = ?', [$employeeId, $this->actor->userId]) > 0;
    }

    /** @param list<int> $ownerIds @return array<int, list<array<string, mixed>>> owner_id => photos */
    public static function forOwners(Db $db, string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ownerIds));
        $out = [];
        foreach ($db->all("SELECT * FROM hr_photos WHERE owner_type = ? AND owner_id IN ($in) AND deleted_at IS NULL ORDER BY id", [$ownerType]) as $p) {
            $out[(int) $p['owner_id']][] = self::row($p);
        }

        return $out;
    }

    public static function row(array $p): array
    {
        return [
            'id' => (int) ($p['id'] ?? 0),
            'url' => 'photos/' . (int) ($p['id'] ?? 0),
            'uploaded_by_name' => $p['uploaded_by_name'] ?? null,
            'created_at' => $p['created_at'] ?? null,
            'size' => (int) ($p['size_bytes'] ?? 0),
            'live' => isset($p['is_live']) ? (bool) $p['is_live'] : null,
        ];
    }
}
