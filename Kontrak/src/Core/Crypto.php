<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Core;

/**
 * Encryption at rest (AES-256-GCM) for identity numbers, documents and link keys.
 * The key is APP_KEY in .env (32 random bytes, base64). Losing it makes the stored documents
 * unreadable, so it belongs in the backup of .env, never in the database or the code.
 */
final class Crypto
{
    private const MAGIC = 'VDC1';

    public static function ready(): bool
    {
        return self::rawKey() !== null && extension_loaded('openssl');
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key('enc'), OPENSSL_RAW_DATA, $iv, $tag, self::MAGIC);
        if ($cipher === false) {
            throw new \RuntimeException('Enkripsi gagal.');
        }

        return self::MAGIC . $iv . $tag . $cipher;
    }

    public static function decrypt(string $blob): string
    {
        if (strlen($blob) < 32 || !str_starts_with($blob, self::MAGIC)) {
            throw new \RuntimeException('Data terenkripsi tidak dikenali.');
        }
        $plain = openssl_decrypt(substr($blob, 32), 'aes-256-gcm', self::key('enc'), OPENSSL_RAW_DATA, substr($blob, 4, 12), substr($blob, 16, 16), self::MAGIC);
        if ($plain === false) {
            throw new \RuntimeException('Data tidak bisa dibuka (APP_KEY berbeda atau file rusak).');
        }

        return $plain;
    }

    /** For text columns. */
    public static function seal(string $plain): string
    {
        return base64_encode(self::encrypt($plain));
    }

    public static function open(?string $sealed): ?string
    {
        return $sealed === null || $sealed === '' ? null : self::decrypt((string) base64_decode($sealed, true));
    }

    /** Keyed hash, so a copy of the database alone is not enough to try out link keys. */
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key('hash'));
    }

    private static function key(string $purpose): string
    {
        $raw = self::rawKey();
        if ($raw === null) {
            throw ApiException::unavailable('Kunci enkripsi (APP_KEY) belum diatur di server.', 'app_key_missing');
        }

        return hash_hkdf('sha256', $raw, 32, 'vandamik-kontrak-' . $purpose);
    }

    private static function rawKey(): ?string
    {
        $raw = base64_decode(Env::get('APP_KEY', '') ?? '', true);

        return $raw !== false && strlen($raw) >= 32 ? $raw : null;
    }
}
