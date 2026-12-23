<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/** GET /v1/admin/audit-logs?category=&user_id=&page=&per_page= */
final class AuditLogController
{
    /** Filter groups shown in the portal. */
    public const CATEGORIES = ['auth', 'user', 'permission', 'module', 'role', 'access', 'profile', 'owner', 'outlet'];

    public function __construct(private readonly Db $db)
    {
    }

    public function index(Request $request): array
    {
        $actor = MeController::actor($request);
        if (!Policy::canViewAuditLog($actor)) {
            throw ApiException::forbidden('Menu ini khusus Owner dan Admin.', 'not_user_manager');
        }

        $where = [];
        $params = [];

        $category = $request->query('category');
        if ($category !== null && in_array($category, self::CATEGORIES, true)) {
            $where[] = 'action LIKE ?';
            $params[] = $category . '.%';
        }

        $userId = $request->query('user_id');
        if ($userId !== null && ctype_digit($userId)) {
            $where[] = "(actor_user_id = ? OR (target_type = 'user' AND target_id = ?))";
            array_push($params, (int) $userId, $userId);
        }

        if (!$actor->fullAccess) {
            // An Admin sees the activity of people in their own outlets, and their own.
            $where[] = '(actor_user_id = ? OR actor_user_id IN (SELECT b.user_id FROM user_outlets a JOIN user_outlets b ON b.outlet_id = a.outlet_id WHERE a.user_id = ?)
                OR (target_type = \'user\' AND target_id IN (SELECT CAST(b.user_id AS CHAR) FROM user_outlets a JOIN user_outlets b ON b.outlet_id = a.outlet_id WHERE a.user_id = ?)))';
            array_push($params, $actor->id, $actor->id, $actor->id);
        }

        $page = max(1, min(10000, (int) ($request->query('page') ?? 1)));
        $perPage = max(10, min(100, (int) ($request->query('per_page') ?? 30)));
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM audit_logs' . $whereSql, $params);
        $rows = $this->db->all(
            'SELECT * FROM audit_logs' . $whereSql . ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $params
        );

        return [
            'items' => array_map([Presenter::class, 'audit'], $rows),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'categories' => self::CATEGORIES,
        ];
    }
}
