<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Database\Db;

final class UserRepository
{
    public const SELECT = 'SELECT u.*, r.role_key, r.name AS role_name, r.hierarchy_level AS role_level,
            r.full_access, r.can_manage_users, r.can_manage_modules, r.can_manage_roles
        FROM app_users u
        JOIN roles r ON r.id = u.role_id';

    public function __construct(private readonly Db $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE u.id = ? AND u.deleted_at IS NULL' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email, bool $forUpdate = false): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE u.email = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [strtolower($email)]);
    }

    /** @return list<string> */
    public function moduleKeys(int $userId): array
    {
        $rows = $this->db->all(
            'SELECT m.module_key FROM user_module_permissions p
             JOIN modules m ON m.id = p.module_id
             WHERE p.user_id = ? ORDER BY m.sort_order, m.name',
            [$userId]
        );

        return array_map(static fn (array $row): string => (string) $row['module_key'], $rows);
    }

    public function countActiveOwners(bool $forUpdate = false): int
    {
        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM app_users u JOIN roles r ON r.id = u.role_id
             WHERE r.role_key = 'owner' AND u.status = 'active'" . ($forUpdate ? ' FOR UPDATE' : '')
        );
    }

    public function anyOwnerExists(): bool
    {
        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM app_users u JOIN roles r ON r.id = u.role_id WHERE r.role_key = 'owner'"
        ) > 0;
    }

    /**
     * Paginated, filtered list for the user-management screen.
     *
     * @param list<int>|null $scope outlets of an Admin; null = all (Owner)
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(?string $query, ?string $roleKey, ?string $status, int $page, int $perPage, ?int $outletId = null, ?array $scope = null): array
    {
        $where = ['u.deleted_at IS NULL'];
        $params = [];
        if ($query !== null) {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR u.job_title LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if ($roleKey !== null) {
            $where[] = 'r.role_key = ?';
            $params[] = $roleKey;
        }
        if ($status !== null) {
            $where[] = 'u.status = ?';
            $params[] = $status;
        }
        if ($outletId !== null) {
            $where[] = '(r.full_access = 1 OR EXISTS (SELECT 1 FROM user_outlets uo WHERE uo.user_id = u.id AND uo.outlet_id = ?))';
            $params[] = $outletId;
        }
        if ($scope !== null) {
            // An Admin sees the people of their own outlets (and people who were not placed anywhere yet).
            $in = $scope === [] ? '0' : implode(',', array_map('intval', $scope));
            $where[] = "(r.full_access = 1 OR NOT EXISTS (SELECT 1 FROM user_outlets x WHERE x.user_id = u.id) OR EXISTS (SELECT 1 FROM user_outlets y WHERE y.user_id = u.id AND y.outlet_id IN ($in)))";
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $total = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM app_users u JOIN roles r ON r.id = u.role_id' . $whereSql,
            $params
        );

        $offset = max(0, ($page - 1) * $perPage);
        $items = $this->db->all(
            'SELECT u.*, r.role_key, r.name AS role_name, r.hierarchy_level AS role_level,
                    r.full_access, r.can_manage_users, r.can_manage_modules, r.can_manage_roles,
                    (SELECT COUNT(*) FROM user_module_permissions p WHERE p.user_id = u.id) AS module_count
             FROM app_users u JOIN roles r ON r.id = u.role_id' . $whereSql . "
             ORDER BY FIELD(u.status, 'active', 'invited', 'inactive'), u.full_name, u.id
             LIMIT " . (int) $perPage . ' OFFSET ' . (int) $offset,
            $params
        );

        return ['items' => $items, 'total' => $total];
    }

    /** Records activity at most every 5 minutes, without touching updated_at. */
    public function touchLastSeen(int $userId): void
    {
        $this->db->run(
            'UPDATE app_users SET last_seen_at = UTC_TIMESTAMP(), updated_at = updated_at
             WHERE id = ? AND (last_seen_at IS NULL OR last_seen_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE)',
            [$userId]
        );
    }
}
