<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Core;

/**
 * Checks uploaded pictures and turns them into clean bytes. The type is detected from the content,
 * never from the name or the browser's claim, and every picture is redrawn by GD: hidden data, scripts
 * and location tags do not survive. Nothing is written to disk here (see Domain\Files).
 */
final class Upload
{
    public const MAX_BYTES = 8388608;

    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int}|null $file
     * @return array{bytes: string, mime: string}
     */
    public static function photo(?array $file, int $maxSide = 2000): array
    {
        [$img] = self::read($file, ['image/jpeg', 'image/png', 'image/webp'], 'JPG, PNG, atau WEBP');
        $w = imagesx($img);
        $h = imagesy($img);
        $k = min(1, $maxSide / max($w, $h));
        $out = self::canvas(max(1, (int) round($w * $k)), max(1, (int) round($h * $k)), false);
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        return ['bytes' => self::jpeg($out, 86), 'mime' => 'image/jpeg'];
    }

    /** Logo: PNG with its transparency kept. @return array{bytes: string, mime: string} */
    public static function logo(?array $file): array
    {
        [$img] = self::read($file, ['image/jpeg', 'image/png', 'image/webp'], 'PNG atau JPG');
        $w = imagesx($img);
        $h = imagesy($img);
        $k = min(1, 800 / max($w, $h));
        $out = self::canvas(max(1, (int) round($w * $k)), max(1, (int) round($h * $k)), true);
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        return ['bytes' => self::png($out), 'mime' => 'image/png'];
    }

    /** The company signature, uploaded as PNG. @return array{bytes: string, mime: string} */
    public static function signatureFile(?array $file): array
    {
        [$img] = self::read($file, ['image/png'], 'PNG (sebaiknya dengan latar transparan)');

        return ['bytes' => self::signature($img, 'file'), 'mime' => 'image/png'];
    }

    /** A signature drawn on the screen, sent as data URL. @return array{bytes: string, mime: string} */
    public static function drawnSignature(mixed $dataUrl): array
    {
        if (!is_string($dataUrl) || strlen($dataUrl) > 700000 || !str_starts_with($dataUrl, 'data:image/png;base64,')) {
            throw ApiException::validation(['signature' => 'Tanda tangan belum dibuat.']);
        }
        $bytes = base64_decode(substr($dataUrl, 22), true);
        $info = $bytes !== false ? @getimagesizefromstring($bytes) : false;
        if ($info === false || $info[2] !== IMAGETYPE_PNG || $info[0] > 3000 || $info[1] > 2000) {
            throw ApiException::validation(['signature' => 'Gambar tanda tangan tidak valid. Hapus lalu ulangi.']);
        }
        $img = @imagecreatefromstring((string) $bytes);
        if ($img === false) {
            throw ApiException::validation(['signature' => 'Gambar tanda tangan tidak valid. Hapus lalu ulangi.']);
        }

        return ['bytes' => self::signature($img, 'signature'), 'mime' => 'image/png'];
    }

    /** PNG with transparency on white, as JPEG for the PDF. @return array{bytes: string, w: int, h: int} */
    public static function flatten(string $bytes): array
    {
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new \RuntimeException('Gambar tidak bisa dibaca.');
        }
        $out = self::canvas(imagesx($img), imagesy($img), false);
        imagecopy($out, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));

        return ['bytes' => self::jpeg($out, 95), 'w' => imagesx($img), 'h' => imagesy($img)];
    }

    // ------------------------------------------------------------------ internals

    /** Cuts away the empty border, makes a white background transparent, and refuses an empty drawing. */
    private static function signature(\GdImage $img, string $field): string
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $k = min(1, 1200 / max($w, $h));
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        $src = self::canvas($nw, $nh, true);
        imagecopyresampled($src, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $transparent = false;
        foreach ([[0, 0], [$nw - 1, 0], [0, $nh - 1], [$nw - 1, $nh - 1]] as [$x, $y]) {
            $transparent = $transparent || ((imagecolorat($src, $x, $y) >> 24) & 0x7F) > 100;
        }
        [$x1, $y1, $x2, $y2, $ink] = [$nw, $nh, -1, -1, 0];
        for ($y = 0; $y < $nh; $y++) {
            for ($x = 0; $x < $nw; $x++) {
                $c = imagecolorat($src, $x, $y);
                $a = ($c >> 24) & 0x7F;
                $light = (int) (((($c >> 16) & 0xFF) * 3 + (($c >> 8) & 0xFF) * 6 + ($c & 0xFF)) / 10);
                if (!$transparent) {
                    $a = $light > 235 ? 127 : ($light > 180 ? (int) (($light - 180) * 2.3) : 0);
                    imagesetpixel($src, $x, $y, imagecolorallocatealpha($src, ($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF, $a));
                }
                if ($a < 90 && $light < 215) {
                    $ink++;
                    $x1 = min($x1, $x);
                    $x2 = max($x2, $x);
                    $y1 = min($y1, $y);
                    $y2 = max($y2, $y);
                }
            }
        }
        if ($ink < 120 || $x2 - $x1 < 24 || max($x2 - $x1, $y2 - $y1) < 50) {
            throw ApiException::validation([$field => $field === 'file' ? 'Tanda tangan tidak terlihat di gambar ini. Pakai coretan gelap di latar transparan.' : 'Tanda tangan terlalu kecil atau kosong. Hapus lalu tulis lebih besar.']);
        }
        $pad = 8;
        $x1 = max(0, $x1 - $pad);
        $y1 = max(0, $y1 - $pad);
        $cw = min($nw - 1, $x2 + $pad) - $x1 + 1;
        $ch = min($nh - 1, $y2 + $pad) - $y1 + 1;
        $out = self::canvas($cw, $ch, true);
        imagecopy($out, $src, 0, 0, $x1, $y1, $cw, $ch);

        return self::png($out);
    }

    /** @return array{0: \GdImage, 1: string} */
    private static function read(?array $file, array $types, string $names): array
    {
        if ($file === null) {
            throw ApiException::validation(['file' => 'Pilih file terlebih dahulu.']);
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > self::MAX_BYTES) {
            throw ApiException::validation(['file' => 'Ukuran file paling besar ' . (self::MAX_BYTES / 1048576) . ' MB.']);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) && !(PHP_SAPI === 'cli' && is_file($file['tmp_name']))) {
            throw ApiException::validation(['file' => 'File gagal diunggah. Coba lagi.']);
        }
        $info = @getimagesize($file['tmp_name']);
        $mime = $info !== false ? (string) $info['mime'] : '';
        if ($info === false || !in_array($mime, $types, true)) {
            throw ApiException::validation(['file' => 'Format file harus ' . $names . '.']);
        }
        if ($info[0] < 60 || $info[1] < 30 || $info[0] * $info[1] > 40_000_000) {
            throw ApiException::validation(['file' => $info[0] * $info[1] > 40_000_000 ? 'Gambar terlalu besar. Pakai foto yang lebih kecil.' : 'Gambar terlalu kecil untuk dibaca.']);
        }
        if (!function_exists('imagecreatefromstring')) {
            throw ApiException::unavailable('Ekstensi PHP gd tidak tersedia di hosting.', 'gd_missing');
        }
        $img = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
        if ($img === false) {
            throw ApiException::validation(['file' => 'File ini rusak atau bukan gambar.']);
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $turn = [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data($file['tmp_name']) ?: [])['Orientation'] ?? 1)] ?? 0;
            $img = $turn !== 0 ? (imagerotate($img, $turn, 0) ?: $img) : $img;
        }

        return [$img, $mime];
    }

    private static function canvas(int $w, int $h, bool $alpha): \GdImage
    {
        $img = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            imagefilledrectangle($img, 0, 0, $w, $h, (int) imagecolorallocatealpha($img, 255, 255, 255, 127));
        } else {
            imagefilledrectangle($img, 0, 0, $w, $h, (int) imagecolorallocate($img, 255, 255, 255));
        }

        return $img;
    }

    private static function jpeg(\GdImage $img, int $quality): string
    {
        ob_start();
        imagejpeg($img, null, $quality);

        return (string) ob_get_clean();
    }

    private static function png(\GdImage $img): string
    {
        ob_start();
        imagepng($img, null, 7);

        return (string) ob_get_clean();
    }
}
