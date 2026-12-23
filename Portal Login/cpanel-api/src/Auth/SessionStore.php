<?php

declare(strict_types=1);

namespace VanDamik\Api\Auth;

use VanDamik\Api\Database\Db;
use VanDamik\Api\Support\Env;

/**
 * Login sessions. The browser keeps a random token in an HttpOnly cookie shared by the
 * Portal, POS and Inventory (same parent domain). The database keeps only its SHA-256 hash,
 * so a database leak does not let anyone sign in.
 */
final class SessionStore
{
    public const TOKEN_PATTERN = '/^vds_[A-Za-z0-9_-]{43}$/';

    public function __construct(private readonly Db $db)
    {
    }

    public static function idleSeconds(): int
    {
        return max(1, Env::int('SESSION_IDLE_HOURS', 168)) * 3600;
    }

    public static function maxSeconds(): int
    {
        return max(1, Env::int('SESSION_MAX_DAYS', 30)) * 86400;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{token: string, id: int} */
    public function create(int $userId, ?string $ip, ?string $userAgent): array
    {
        $token = 'vds_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = $this->db->insert(
            'INSERT INTO auth_sessions (user_id, token_hash, ip_address, user_agent, created_at, last_seen_at, expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND)',
            [$userId, self::hash($token), $ip !== null ? mb_substr($ip, 0, 45) : null, $userAgent !== null ? mb_substr($userAgent, 0, 255) : null, self::maxSeconds()]
        );
        // Keep the table small: forget sessions that ended more than 30 days ago.
        if (random_int(1, 50) === 1) {
            $this->db->run('DELETE FROM auth_sessions WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY OR revoked_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
        }

        return ['token' => $token, 'id' => $id];
    }

    /**
     * The session for this token, with "state": ok | expired | revoked.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $token): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $row = $this->db->one(
            'SELECT s.*, (s.expires_at <= UTC_TIMESTAMP() OR s.last_seen_at <= UTC_TIMESTAMP() - INTERVAL ? SECOND) AS is_expired
             FROM auth_sessions s WHERE s.token_hash = ?',
            [self::idleSeconds(), self::hash($token)]
        );
        if ($row === null) {
            return null;
        }
        $row['state'] = $row['revoked_at'] !== null ? 'revoked' : ((int) $row['is_expired'] === 1 ? 'expired' : 'ok');

        return $row;
    }

    /** Slides the idle timeout, at most once a minute per session. */
    public function touch(int $sessionId): void
    {
        $this->db->run(
            'UPDATE auth_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE id = ? AND last_seen_at < UTC_TIMESTAMP() - INTERVAL 60 SECOND',
            [$sessionId]
        );
    }

    public function revoke(int $sessionId, string $reason): void
    {
        $this->db->run('UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(), revoke_reason = ? WHERE id = ? AND revoked_at IS NULL', [$reason, $sessionId]);
    }

    /** Signs the user out everywhere (optionally except the current device). Returns how many ended. */
    public function revokeAllForUser(int $userId, string $reason, ?int $exceptSessionId = null): int
    {
        return $this->db->run(
            'UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(), revoke_reason = ?
             WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()' . ($exceptSessionId !== null ? ' AND id <> ?' : ''),
            $exceptSessionId !== null ? [$reason, $userId, $exceptSessionId] : [$reason, $userId]
        );
    }

    public function countActive(int $userId): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM auth_sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()
             AND last_seen_at > UTC_TIMESTAMP() - INTERVAL ? SECOND',
            [$userId, self::idleSeconds()]
        );
    }

    /** Set-Cookie value that stores (or, with null, removes) the session token. */
    public static function cookie(?string $token): string
    {
        $parts = [self::cookieName() . '=' . ($token ?? 'deleted'), 'Path=/', 'HttpOnly', 'SameSite=Lax'];
        $parts[] = $token === null ? 'Max-Age=0' : 'Max-Age=' . self::maxSeconds();
        if ($token === null) {
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:00 GMT';
        }
        $domain = Env::get('SESSION_COOKIE_DOMAIN');
        if ($domain !== null && preg_match('/^[a-z0-9.-]+$/i', $domain) === 1) {
            $parts[] = 'Domain=' . ltrim($domain, '.');
        }
        if (Env::bool('SESSION_COOKIE_SECURE', true)) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    public static function cookieName(): string
    {
        $name = Env::get('SESSION_COOKIE_NAME', 'vdos_session') ?? 'vdos_session';

        return preg_match('/^[A-Za-z0-9_]{1,40}$/', $name) === 1 ? $name : 'vdos_session';
    }
}
