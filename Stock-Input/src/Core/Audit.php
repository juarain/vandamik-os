<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

use VanDamik\StockInput\Auth\Actor;

/** Writes the module audit log. Secrets are stripped from the context. */
final class Audit
{
    private const SECRET_KEYS = '/(password|token|secret|authorization|cookie|api_key|private_key)$/i';

    public function __construct(
        private readonly Db $db,
        private readonly string $table,
        private readonly ?Actor $actor,
        private readonly string $ip = '',
        private readonly string $userAgent = '',
    ) {
    }

    /** @param array<string, mixed> $context */
    public function record(string $action, ?string $targetType = null, int|string|null $targetId = null, ?string $label = null, array $context = []): void
    {
        $context = self::clean($context);
        $this->db->run(
            "INSERT INTO {$this->table} (outlet_id, action, actor_id, actor_name, target_type, target_id, target_label, context, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                Outlet::isAll() ? null : (int) Outlet::current()['id'],
                $action,
                $this->actor?->userId,
                $this->actor?->name,
                $targetType,
                $targetId === null ? null : (string) $targetId,
                $label === null ? null : mb_substr($label, 0, 191),
                $context === [] ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $this->ip !== '' ? mb_substr($this->ip, 0, 45) : null,
                $this->userAgent !== '' ? mb_substr($this->userAgent, 0, 255) : null,
            ]
        );
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function clean(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key) === 1) {
                unset($context[$key]);
            } elseif (is_array($value)) {
                $context[$key] = self::clean($value);
            }
        }

        return $context;
    }
}
