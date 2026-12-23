<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Response;

/** Private files (logo, signatures, identity photos, PDFs): encrypted, outside the web folder, read only through the API. */
final class Files
{
    public function __construct(private readonly Db $db, private readonly string $directory)
    {
    }

    public function put(string $kind, string $bytes, string $mime, ?int $contractId, ?string $by): int
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true)) {
            throw ApiException::unavailable('Folder penyimpanan tidak dapat ditulis.', 'storage_unwritable');
        }
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (@file_put_contents($this->directory . '/' . $name, Crypto::encrypt($bytes), LOCK_EX) === false) {
            throw ApiException::unavailable('File tidak dapat disimpan. Coba lagi.', 'storage_unwritable');
        }
        @chmod($this->directory . '/' . $name, 0600);

        return $this->db->insert(
            'INSERT INTO ct_files (kind, contract_id, file_name, mime, size_bytes, sha256, uploaded_by_name) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$kind, $contractId, $name, $mime, strlen($bytes), hash('sha256', $bytes), $by]
        );
    }

    /** @return array<string, mixed>|null */
    public function row(?int $id): ?array
    {
        return $id === null ? null : $this->db->one('SELECT * FROM ct_files WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    /** The original bytes; refused when the stored file was changed in any way. */
    public function bytes(?int $id): string
    {
        $row = $this->row($id) ?? throw ApiException::notFound('File tidak ditemukan.', 'file_missing');
        $raw = preg_match('/^[a-f0-9]{32}\.bin$/', (string) $row['file_name']) === 1 ? @file_get_contents($this->directory . '/' . $row['file_name']) : false;
        if ($raw === false) {
            throw ApiException::notFound('File tidak ditemukan di penyimpanan.', 'file_missing');
        }
        try {
            $bytes = Crypto::decrypt($raw);
        } catch (\RuntimeException) {
            $bytes = ''; // changed on disk, or another APP_KEY
        }
        if (!hash_equals((string) $row['sha256'], hash('sha256', $bytes))) {
            throw ApiException::conflict('Isi file tidak cocok dengan catatan. Hubungi Owner.', 'file_changed');
        }

        return $bytes;
    }

    public function serve(?int $id, ?string $downloadName = null): Response
    {
        $row = $this->row($id) ?? throw ApiException::notFound('File tidak ditemukan.', 'file_missing');

        return Response::file($this->bytes($id), (string) $row['mime'], $downloadName);
    }

    /** Removes the content for good; the row stays as a trace. */
    public function erase(?int $id): void
    {
        $row = $this->row($id);
        if ($row === null) {
            return;
        }
        if (preg_match('/^[a-f0-9]{32}\.bin$/', (string) $row['file_name']) === 1) {
            @unlink($this->directory . '/' . $row['file_name']);
        }
        $this->db->run('UPDATE ct_files SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }
}
