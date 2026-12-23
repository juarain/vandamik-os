<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Http\ApiException;

/**
 * Profile photos. The browser shrinks the photo first; the server decodes it, checks it really
 * is a picture, and re-draws it as a 256×256 JPEG (drops hidden data and anything that is not
 * an image). Files live in STORAGE_PATH/avatars and are served by GET /v1/avatars/{file}.
 */
final class Avatars
{
    public const SIZE = 256;
    public const MAX_BYTES = 45000;
    public const FILE_PATTERN = '[1-9][0-9]{0,9}-[a-f0-9]{16}\.jpg';

    public function __construct(private readonly string $directory)
    {
    }

    public function store(int $userId, string $dataUrl): string
    {
        if (preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m) !== 1) {
            throw ApiException::validation(['image' => 'Pilih file gambar JPG, PNG, atau WebP.']);
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            throw ApiException::validation(['image' => 'Gambar tidak dapat dibaca.']);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ApiException::validation(['image' => 'Gambar terlalu besar setelah diperkecil. Coba foto lain.']);
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 16 || $info[1] < 16 || $info[0] > 2048 || $info[1] > 2048) {
            throw ApiException::validation(['image' => 'File ini bukan gambar yang didukung.']);
        }
        if (!function_exists('imagecreatefromstring')) {
            throw ApiException::unavailable('Ekstensi PHP GD tidak tersedia di server.', 'gd_missing');
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw ApiException::validation(['image' => 'Gambar tidak dapat dibaca.']);
        }
        $w = imagesx($source);
        $h = imagesy($source);
        $side = min($w, $h);
        $out = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::SIZE, self::SIZE, $side, $side);
        imagedestroy($source);

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true)) {
            throw ApiException::unavailable('Folder penyimpanan foto tidak dapat dibuat.', 'storage_unwritable');
        }
        $name = $userId . '-' . bin2hex(random_bytes(8)) . '.jpg';
        $ok = imagejpeg($out, $this->directory . '/' . $name, 86);
        imagedestroy($out);
        if (!$ok) {
            throw ApiException::unavailable('Foto gagal disimpan.', 'storage_unwritable');
        }

        return '/v1/avatars/' . $name;
    }

    public function delete(?string $url): void
    {
        if ($url !== null && preg_match('#^/v1/avatars/(' . self::FILE_PATTERN . ')$#', $url, $m) === 1) {
            @unlink($this->directory . '/' . $m[1]);
        }
    }

    public function read(string $name): ?string
    {
        if (preg_match('#^' . self::FILE_PATTERN . '$#', $name) !== 1) {
            return null;
        }
        $bytes = @file_get_contents($this->directory . '/' . $name);

        return $bytes === false ? null : $bytes;
    }
}
