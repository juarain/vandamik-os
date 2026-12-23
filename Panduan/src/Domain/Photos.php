<?php

declare(strict_types=1);

namespace VanDamik\Panduan\Domain;

use VanDamik\Panduan\Auth\Actor;
use VanDamik\Panduan\Core\ApiException;
use VanDamik\Panduan\Core\Db;
use VanDamik\Panduan\Core\Response;
use VanDamik\Panduan\Core\Upload;

/** Pictures an Admin adds to a guide. Stored outside the public folder, re-encoded, served through the API. */
final class Photos
{
    private const MAX_BYTES = 10485760;

    public function __construct(private readonly Db $db, private readonly Actor $actor, private readonly string $directory)
    {
    }

    /** @param array{name: string, type: string, tmp_name: string, error: int, size: int}|null $file */
    public function store(?array $file): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat menambah gambar.');
        if ($file === null) {
            throw ApiException::validation(['file' => 'Pilih gambar terlebih dahulu.']);
        }
        $name = Upload::storeImage($file, $this->directory, self::MAX_BYTES, 1600, true);
        $id = $this->db->insert(
            'INSERT INTO kb_photos (file_name, size_bytes, uploaded_by, uploaded_by_name) VALUES (?, ?, ?, ?)',
            [$name, (int) (@filesize($this->directory . '/' . $name) ?: 0), $this->actor->userId, $this->actor->name]
        );

        return ['id' => $id, 'ref' => 'p:' . $id, 'url' => 'photos/' . $id];
    }

    public function serve(int $id): Response
    {
        $this->actor->require('guides.read', 'Anda tidak memiliki izin melihat gambar ini.');
        $name = (string) ($this->db->scalar('SELECT file_name FROM kb_photos WHERE id = ?', [$id]) ?? '');
        $path = $this->directory . '/' . $name;
        if (!Upload::isSafeName($name) || !is_file($path)) {
            throw ApiException::notFound('Gambar tidak ditemukan.', 'photo_missing');
        }

        return Response::file((string) file_get_contents($path), Upload::contentType($name))->withHeaders(['Cache-Control' => 'private, max-age=86400']);
    }
}
