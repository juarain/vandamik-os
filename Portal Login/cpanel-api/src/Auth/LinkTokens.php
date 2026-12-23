<?php

declare(strict_types=1);

namespace VanDamik\Api\Auth;

use VanDamik\Api\Database\Db;

/**
 * One-time links: account activation (invitation), password reset, and the first Owner setup.
 * Only the SHA-256 hash is stored; a link works once and only until it expires.
 * Creating a new link of the same kind for a user cancels the previous one.
 */
final class LinkTokens
{
    public const PATTERN = '/^vdl_[A-Za-z0-9_-]{43}$/';

    public const ACTIVATION_TTL = 7 * 86400;
    public const RESET_TTL_EMAIL = 3600;
    public const RESET_TTL_ADMIN = 86400;
    public const OWNER_SETUP_TTL = 2 * 86400;

    public function __construct(private readonly Db $db)
    {
    }

    public function issue(string $purpose, ?int $userId, int $ttlSeconds, ?int $createdBy): string
    {
        $this->cancel($purpose, $userId);
        $token = 'vdl_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->run(
            'INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, created_by) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? SECOND, ?)',
            [$userId, $purpose, hash('sha256', $token), $ttlSeconds, $createdBy]
        );

        return $token;
    }

    /**
     * A usable link (not used, not expired) of this purpose, optionally locked for update.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $token, string $purpose, bool $forUpdate = false): ?array
    {
        if (preg_match(self::PATTERN, $token) !== 1) {
            return null;
        }

        return $this->db->one(
            'SELECT * FROM auth_tokens WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
                . ($forUpdate ? ' FOR UPDATE' : ''),
            [hash('sha256', $token), $purpose]
        );
    }

    public function markUsed(int $id): void
    {
        $this->db->run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }

    /** Cancels every unused link of this purpose (for one user, or the user-less Owner setup links). */
    public function cancel(string $purpose, ?int $userId): void
    {
        if ($userId === null) {
            $this->db->run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE purpose = ? AND user_id IS NULL AND used_at IS NULL', [$purpose]);
        } else {
            $this->db->run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE purpose = ? AND user_id = ? AND used_at IS NULL', [$purpose, $userId]);
        }
    }

    public function cancelAllForUser(int $userId): void
    {
        $this->db->run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    /** When the user's current invitation link expires, or null. */
    public function pendingExpiry(int $userId, string $purpose): ?string
    {
        $value = $this->db->scalar(
            'SELECT MAX(expires_at) FROM auth_tokens WHERE user_id = ? AND purpose = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$userId, $purpose]
        );

        return is_string($value) ? $value : null;
    }
}
