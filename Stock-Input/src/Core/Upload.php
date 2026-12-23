<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Image uploads (receipt photos). The file type is detected from the content,
 * never from the name or the browser's claim. When GD is available the image is
 * re-encoded (strips hidden data and scripts, shrinks huge phone photos).
 * Files are stored outside the public folder with a random name.
 */
final class Upload
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file
     * @return string stored file name
     */
    public static function storeImage(array $file, string $directory, int $maxBytes, int $maxSide = 1600, bool $reencode = true): string
    {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $maxBytes) {
            throw ApiException::validation(['file' => 'Ukuran foto maksimal ' . round($maxBytes / 1048576, 1) . ' MB.']);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) && !self::isTestFile($file['tmp_name'])) {
            throw ApiException::validation(['file' => 'Foto gagal diunggah. Coba lagi.']);
        }

        $mime = self::detect($file['tmp_name']);
        if ($mime === null || !isset(self::TYPES[$mime])) {
            throw ApiException::validation(['file' => 'Format foto harus JPG, PNG, atau WEBP.']);
        }
        $info = @getimagesize($file['tmp_name']);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40_000_000) {
            throw ApiException::validation(['file' => 'File bukan gambar yang valid.']);
        }

        if (!is_dir($directory) && !@mkdir($directory, 0750, true)) {
            throw ApiException::unavailable('Folder penyimpanan tidak dapat ditulis.', 'storage_unwritable');
        }

        $name = bin2hex(random_bytes(12));
        // QRIS images are kept byte-for-byte: re-compressing could blur the QR code.
        $reencoded = $reencode ? self::reencode($file['tmp_name'], $mime, $info[0], $info[1], $maxSide) : null;
        if ($reencoded !== null) {
            $target = $name . '.jpg';
            if (@file_put_contents($directory . '/' . $target, $reencoded, LOCK_EX) === false) {
                throw ApiException::unavailable('Foto tidak dapat disimpan.', 'storage_unwritable');
            }

            return $target;
        }

        $target = $name . '.' . self::TYPES[$mime];
        if (!@copy($file['tmp_name'], $directory . '/' . $target)) {
            throw ApiException::unavailable('Foto tidak dapat disimpan.', 'storage_unwritable');
        }

        return $target;
    }

    public static function contentType(string $fileName): string
    {
        return match (strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    /** Only names produced by storeImage() are ever read back (no path traversal). */
    public static function isSafeName(?string $name): bool
    {
        return is_string($name) && preg_match('/^[a-f0-9]{24}\.(jpg|png|webp)$/', $name) === 1;
    }

    private static function detect(string $path): ?string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo !== false ? finfo_file($finfo, $path) : false;

            return is_string($mime) ? $mime : null;
        }
        $head = (string) @file_get_contents($path, false, null, 0, 12);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG") => 'image/png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    private static function reencode(string $path, string $mime, int $w, int $h, int $maxSide): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
            return null;
        }
        $src = match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };
        if ($src === false) {
            return null;
        }
        $scale = min(1, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 82);
        $data = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return $data !== '' ? $data : null;
    }

    /** Integration tests post files through PHP's built-in server, where is_uploaded_file() works too. */
    private static function isTestFile(string $path): bool
    {
        return PHP_SAPI === 'cli' && is_file($path);
    }
}
