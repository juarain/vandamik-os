<?php

declare(strict_types=1);

namespace VanDamik\Api\Auth;

/**
 * Password hashing and the password rule. Passwords are never stored, logged or returned:
 * only the Argon2id hash (bcrypt where Argon2 is missing) is kept in app_users.password_hash.
 */
final class Passwords
{
    public const MIN_LENGTH = 8;
    /** bcrypt only reads the first 72 bytes; refusing longer input keeps both algorithms honest. */
    public const MAX_BYTES = 72;

    private const COMMON = [
        'password', 'password1', 'password123', '12345678', '123456789', '1234567890', '87654321', '11111111',
        '00000000', '12341234', 'qwerty123', 'qwertyuiop', 'asdfghjkl', 'iloveyou', 'admin123', 'admin1234',
        'bismillah', 'indonesia', 'sayangku', 'katasandi', 'rahasia123', 'vandamik', 'vandamik123', 'kasir123',
        'abcd1234', 'abc12345', 'passw0rd', 'welcome1', 'superman', 'sandi123',
    ];

    /** A valid hash of a random string, used so unknown emails take as long as wrong passwords. */
    private static ?string $dummy = null;

    public static function hash(string $password): string
    {
        return defined('PASSWORD_ARGON2ID')
            ? password_hash($password, PASSWORD_ARGON2ID)
            : password_hash($password, PASSWORD_BCRYPT, ['cost' => 11]);
    }

    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            password_verify($password, self::$dummy ??= self::hash(bin2hex(random_bytes(16))));

            return false;
        }

        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return defined('PASSWORD_ARGON2ID')
            ? password_needs_rehash($hash, PASSWORD_ARGON2ID)
            : password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 11]);
    }

    /** Indonesian message when the new password breaks the rule, or null when it is fine. */
    public static function problem(mixed $password, string $email = '', string $name = ''): ?string
    {
        if (!is_string($password) || $password === '') {
            return 'Password wajib diisi.';
        }
        if (!mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'Password mengandung karakter yang tidak diizinkan.';
        }
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Password minimal ' . self::MIN_LENGTH . ' karakter.';
        }
        if (strlen($password) > self::MAX_BYTES) {
            return 'Password terlalu panjang (maksimal ' . self::MAX_BYTES . ' karakter).';
        }
        $lower = mb_strtolower($password);
        $compact = preg_replace('/\s+/', '', $lower) ?? $lower;
        if (in_array($compact, self::COMMON, true) || preg_match('/^(.)\1+$/u', $compact) === 1) {
            return 'Password ini terlalu mudah ditebak. Gunakan gabungan kata dan angka yang tidak umum.';
        }
        $local = $email !== '' ? mb_strtolower((string) strstr($email, '@', true)) : '';
        if ($lower === mb_strtolower($email) || ($local !== '' && mb_strlen($local) >= 4 && $compact === $local)) {
            return 'Password tidak boleh sama dengan email.';
        }
        $nameCompact = preg_replace('/\s+/', '', mb_strtolower($name)) ?? '';
        if ($nameCompact !== '' && $compact === $nameCompact) {
            return 'Password tidak boleh sama dengan nama.';
        }

        return null;
    }
}
