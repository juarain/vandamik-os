<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

/** Shapes database rows into the JSON the portal receives. Dates are ISO-8601 UTC. */
final class Presenter
{
    public static function time(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return str_replace(' ', 'T', $value) . 'Z';
    }

    /** @param array<string, mixed> $row user row joined with role */
    public static function user(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'full_name' => (string) $row['full_name'],
            'job_title' => $row['job_title'] !== null ? (string) $row['job_title'] : null,
            'status' => (string) $row['status'],
            'avatar_url' => self::avatar($row['avatar_url'] ?? null),
            'role' => [
                'key' => (string) $row['role_key'],
                'name' => (string) $row['role_name'],
                'level' => (int) $row['role_level'],
            ],
            'full_access' => (bool) $row['full_access'],
            'created_at' => self::time($row['created_at']),
            'activated_at' => self::time($row['activated_at'] ?? null),
            'last_login_at' => self::time($row['last_login_at'] ?? null),
            'last_seen_at' => self::time($row['last_seen_at'] ?? null),
        ];
    }

    /** @param array<string, mixed> $row roles row */
    public static function role(array $row): array
    {
        return [
            'key' => (string) $row['role_key'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'level' => (int) $row['hierarchy_level'],
            'full_access' => (bool) $row['full_access'],
            'can_manage_users' => (bool) $row['can_manage_users'],
            'can_manage_modules' => (bool) $row['can_manage_modules'],
            'can_manage_roles' => (bool) $row['can_manage_roles'],
            'is_system' => (bool) $row['is_system'],
        ];
    }

    /** @param array<string, mixed> $row audit_logs row */
    public static function audit(array $row): array
    {
        $context = $row['context'] !== null ? json_decode((string) $row['context'], true) : null;

        return [
            'id' => (int) $row['id'],
            'action' => (string) $row['action'],
            'actor' => [
                'id' => $row['actor_user_id'] !== null ? (int) $row['actor_user_id'] : null,
                'label' => $row['actor_label'] !== null ? (string) $row['actor_label'] : null,
            ],
            'target' => [
                'type' => $row['target_type'],
                'id' => $row['target_id'],
                'label' => $row['target_label'],
            ],
            'context' => is_array($context) ? $context : null,
            'ip_address' => $row['ip_address'],
            'created_at' => self::time($row['created_at']),
        ];
    }

    /** Only photos stored by this API (see Avatars) are passed to the portal. */
    public static function avatar(mixed $url): ?string
    {
        if (!is_string($url) || preg_match('#^/v1/avatars/' . Avatars::FILE_PATTERN . '$#', $url) !== 1) {
            return null;
        }

        return $url;
    }
}
