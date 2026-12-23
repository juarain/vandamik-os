<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Outlet;
use VanDamik\StockInput\Core\Response;
use VanDamik\StockInput\Core\Support;
use VanDamik\StockInput\Core\Upload;

/**
 * Photos of goods: arriving orders, stock counts, quick reports, and the Admin's example photos.
 * Stored outside the public folder with random names, re-encoded (strips hidden data), and only
 * served through the API to people who have access to this app.
 *
 * A photo is sent as soon as it is taken. The photo of a quick report is sent before the report exists: it waits as
 * "staged", only its uploader can see, use or remove it, and it is deleted after a day when nobody used it. Every
 * upload carries a key made by the browser, so sending the same photo again never stores it twice.
 */
final class Photos
{
    public const MAX_PER_OWNER = 6;
    private const STAGED_HOURS = 24;
    private const MAX_STAGED = 30;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly string $directory,
        private readonly int $maxBytes,
    ) {
    }

    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int}|null $file
     * @param bool|null $live true = taken with the live camera inside the app; null = not relevant
     */
    public function store(?array $file, string $ownerType, int $ownerId, ?bool $live = null): array
    {
        return $this->insert($this->write($file), $ownerType, $ownerId, $live, null);
    }

    /**
     * Adds a photo to a record that already exists, once per key. $check runs in the same transaction, just before
     * the photo is noted: it must lock the record and refuse when that was sent in the meantime.
     * @param callable(): mixed $check
     */
    public function add(?array $file, string $ownerType, int $ownerId, ?bool $live, ?string $key, callable $check): array
    {
        $same = function () use ($key, $ownerType, $ownerId): ?array {
            $p = $this->sent($key);
            if ($p !== null && ($p['owner_type'] !== $ownerType || (int) $p['owner_id'] !== $ownerId)) {
                throw ApiException::conflict('Foto ini sudah dipakai di tempat lain. Ambil foto lagi.', 'photo_used');
            }

            return $p === null ? null : self::row($p);
        };
        $old = $same();
        if ($old !== null) {
            return $old;
        }
        $name = $this->write($file);
        try {
            return $this->db->transaction(function () use ($check, $ownerType, $ownerId, $name, $live, $key): array {
                $check();
                $this->requireRoom($ownerType, $ownerId);

                return $this->insert($name, $ownerType, $ownerId, $live, $key);
            });
        } catch (\Throwable $e) {
            $this->forget($name);
            $old = $e instanceof \PDOException && Db::isDuplicateKey($e) ? $same() : null;

            return $old ?? throw $e;
        }
    }

    /** A photo for a report that is still being written. */
    public function stage(?array $file, ?string $key, ?bool $live): array
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin mengunggah foto.');
        $old = $this->sent($key);
        if ($old !== null) {
            return self::row($old);
        }
        foreach ($this->db->all("SELECT * FROM stockin_photos WHERE owner_type = 'staged' AND owner_id = 0 AND created_at < ? LIMIT 50", [gmdate('Y-m-d H:i:s', time() - self::STAGED_HOURS * 3600)]) as $p) {
            $this->erase($p);
        }
        if ((int) $this->db->scalar("SELECT COUNT(*) FROM stockin_photos WHERE owner_type = 'staged' AND owner_id = 0 AND uploaded_by = ?", [$this->actor->userId]) >= self::MAX_STAGED) {
            throw ApiException::conflict('Terlalu banyak foto yang belum dipakai. Coba lagi besok.', 'too_many_staged');
        }
        $name = $this->write($file);
        try {
            return $this->insert($name, 'staged', 0, $live, $key);
        } catch (\PDOException $e) {
            $this->forget($name);
            $old = Db::isDuplicateKey($e) ? $this->sent($key) : null;

            return $old !== null ? self::row($old) : throw $e;
        }
    }

    /** Ties a waiting photo to its record: only by the person who sent it, and only once. Call it inside the transaction. */
    public function claim(int $id, string $ownerType, int $ownerId): void
    {
        $p = $this->db->one("SELECT * FROM stockin_photos WHERE id = ? AND uploaded_by = ? AND owner_type = 'staged' AND deleted_at IS NULL FOR UPDATE", [$id, $this->actor->userId]);
        if ($p === null || !Outlet::permits($p['outlet_id'])) {
            throw ApiException::conflict('Foto tidak ditemukan. Ambil foto lagi.', 'photo_unavailable');
        }
        $this->db->run('UPDATE stockin_photos SET owner_type = ?, owner_id = ?, outlet_id = ? WHERE id = ?', [$ownerType, $ownerId, (int) Outlet::current()['id'], $id]);
    }

    /** The user took another photo or closed the form. */
    public function discard(int $id): array
    {
        $p = $this->db->one("SELECT * FROM stockin_photos WHERE id = ? AND uploaded_by = ? AND owner_type = 'staged'", [$id, $this->actor->userId]);

        return ['removed' => $p !== null && $this->erase($p)];
    }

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
    private function sent(?string $key): ?array
    {
        $p = $key === null ? null : $this->db->one('SELECT * FROM stockin_photos WHERE uploaded_by = ? AND upload_key = ?', [$this->actor->userId, $key]);
        if ($p !== null && $p['deleted_at'] !== null) {
            throw ApiException::conflict('Foto ini sudah dihapus.', 'photo_removed');
        }

        return $p;
    }

    private function write(?array $file): string
    {
        if ($file === null) {
            throw ApiException::validation(['file' => 'Ambil foto terlebih dahulu.']);
        }

        return Upload::storeImage($file, $this->directory, $this->maxBytes, 1600, true);
    }

    private function insert(string $name, string $ownerType, int $ownerId, ?bool $live, ?string $key): array
    {
        $id = $this->db->insert(
            'INSERT INTO stockin_photos (outlet_id, owner_type, owner_id, file_name, size_bytes, is_live, upload_key, uploaded_by, uploaded_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) Outlet::current()['id'], $ownerType, $ownerId, $name, (int) (@filesize($this->directory . '/' . $name) ?: 0), $live === null ? null : (int) $live, $key, $this->actor->userId, $this->actor->name]
        );

        return self::row($this->db->one('SELECT * FROM stockin_photos WHERE id = ?', [$id]) ?? []);
    }

    private function forget(string $name): void
    {
        if (Upload::isSafeName($name)) {
            @unlink($this->directory . '/' . $name);
        }
    }

    private function erase(array $p): bool
    {
        // The condition decides, not the row read before: it may have been claimed in between.
        if ($this->db->run("DELETE FROM stockin_photos WHERE id = ? AND owner_type = 'staged'", [(int) $p['id']]) !== 1) {
            return false;
        }
        $this->forget((string) $p['file_name']);

        return true;
    }

    private function requireRoom(string $ownerType, int $ownerId): void
    {
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM stockin_photos WHERE owner_type = ? AND owner_id = ? AND deleted_at IS NULL', [$ownerType, $ownerId]) >= self::MAX_PER_OWNER) {
            throw ApiException::validation(['file' => 'Maksimal ' . self::MAX_PER_OWNER . ' foto di sini.']);
        }
    }

    /** Soft delete: the file stays for the audit trail. */
    public function softDelete(int $id): void
    {
        $this->db->run('UPDATE stockin_photos SET deleted_at = UTC_TIMESTAMP() WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    public function serve(int $id): Response
    {
        $this->actor->require('stock.input', 'Anda tidak memiliki izin melihat foto ini.');
        $p = $this->db->one('SELECT * FROM stockin_photos WHERE id = ?', [$id]) ?? throw ApiException::notFound('Foto tidak ditemukan.');
        if (!Outlet::permits($p['outlet_id']) || ($p['owner_type'] === 'staged' && (int) $p['uploaded_by'] !== $this->actor->userId)) {
            throw ApiException::notFound('Foto tidak ditemukan.');
        }
        $name = (string) $p['file_name'];
        $path = $this->directory . '/' . $name;
        if (!Upload::isSafeName($name) || !is_file($path)) {
            throw ApiException::notFound('File foto tidak ditemukan di server.', 'photo_missing');
        }

        return Response::file((string) file_get_contents($path), Upload::contentType($name))->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /** @param list<int> $ownerIds @return array<int, list<array<string, mixed>>> owner_id => photos */
    public static function forOwners(Db $db, string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ownerIds));
        $out = [];
        foreach ($db->all("SELECT * FROM stockin_photos WHERE owner_type = ? AND owner_id IN ($in) AND deleted_at IS NULL ORDER BY id", [$ownerType]) as $p) {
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
            'live' => isset($p['is_live']) ? (bool) $p['is_live'] : null,
        ];
    }
}
