<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Database\Db;

final class RoleRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    /** @return list<array<string, mixed>> highest level first */
    public function all(): array
    {
        return $this->db->all(
            'SELECT r.*, (SELECT COUNT(*) FROM app_users u WHERE u.role_id = r.id AND u.deleted_at IS NULL) AS user_count
             FROM roles r ORDER BY r.hierarchy_level DESC, r.name'
        );
    }

    /** @return array<string, mixed>|null */
    public function findByKey(string $roleKey, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM roles WHERE role_key = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$roleKey]);
    }
}
