<?php

declare(strict_types=1);

namespace VanDamik\Api\Audit;

use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Database\Db;

/**
 * Writes the audit trail. Context is scrubbed so passwords, tokens, secrets,
 * tickets or keys can never end up in the log, even by mistake.
 */
final class AuditLogger
{
    private const SENSITIVE_KEY = '/pass(word)?|secret|token|authorization|cookie|ticket|api[_-]?key|jwt|signature|credential/i';

    public function __construct(
        private readonly Db $db,
        private readonly ?string $ipAddress = null,
        private readonly ?string $userAgent = null,
    ) {
    }

    /**
     * @param array<string, mixed> $context safe, human-relevant details (old/new values, module keys…)
     * @return bool false when an entry with the same event_id already existed
     */
    public function record(
        string $action,
        ?Actor $actor = null,
        ?string $targetType = null,
        string|int|null $targetId = null,
        ?string $targetLabel = null,
        array $context = [],
        ?string $eventId = null,
        ?int $actorUserId = null,
        ?string $actorLabel = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): bool {
        $context = self::scrub($context);

        return $this->db->run(
            'INSERT IGNORE INTO audit_logs
                (event_id, action, actor_user_id, actor_label, target_type, target_id, target_label, context, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $eventId,
                $action,
                $actor?->id ?? $actorUserId,
                self::cut($actor?->label() ?? $actorLabel, 191),
                $targetType,
                $targetId === null ? null : (string) $targetId,
                self::cut($targetLabel, 191),
                $context === [] ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                self::cut($ipAddress ?? $this->ipAddress, 45),
                self::cut($userAgent ?? $this->userAgent, 255),
            ]
        ) > 0;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function scrub(array $data, int $depth = 0): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = $depth < 3 ? self::scrub($value, $depth + 1) : '[…]';
            } elseif (is_string($value)) {
                $clean[$key] = self::cut($value, 500);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    private static function cut(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
    }
}
