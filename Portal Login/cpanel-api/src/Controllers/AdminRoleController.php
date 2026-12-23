<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\RoleRepository;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/** Role settings. Only the Owner may change what other roles are allowed to do. */
final class AdminRoleController
{
    public function __construct(
        private readonly Db $db,
        private readonly RoleRepository $roles,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/admin/roles */
    public function index(Request $request): array
    {
        $actor = MeController::actor($request);
        if (!$actor->canManageUsers && !Policy::canManageRoles($actor)) {
            throw ApiException::forbidden('Menu ini khusus Owner dan Admin.', 'not_user_manager');
        }
        $canEdit = Policy::canManageRoles($actor);

        return [
            'items' => array_map(static fn (array $role): array => Presenter::role($role) + [
                'user_count' => (int) $role['user_count'],
                'editable' => $canEdit && !(bool) $role['full_access'] && (int) $role['hierarchy_level'] < 100,
                'assignable' => Policy::canAssignRole($actor, $role),
            ], $this->roles->all()),
            'can_edit' => $canEdit,
        ];
    }

    /** PUT /v1/admin/roles/{key} — body: {"can_manage_users": bool, "can_manage_modules": bool} */
    public function update(Request $request, array $params): array
    {
        $actor = MeController::actor($request);
        if (!Policy::canManageRoles($actor)) {
            throw ApiException::forbidden('Hanya Owner yang dapat mengatur role.', 'owner_only');
        }

        $this->db->transaction(function () use ($request, $params, $actor): void {
            $role = $this->roles->findByKey($params['key'], true) ?? throw ApiException::notFound('Role tidak ditemukan.', 'role_not_found');
            if ((bool) $role['full_access'] || (int) $role['hierarchy_level'] >= 100) {
                throw ApiException::forbidden('Hak akses role Owner tidak dapat diubah.', 'owner_role_locked');
            }

            $validator = new Validator($request->json());
            $updates = [];
            foreach (['can_manage_users' => 'Kelola pengguna', 'can_manage_modules' => 'Kelola modul'] as $field => $label) {
                if ($validator->has($field)) {
                    $updates[$field] = $validator->bool($field, $label);
                }
            }
            $validator->validate();

            $changes = [];
            foreach ($updates as $field => $value) {
                if ($value !== (bool) $role[$field]) {
                    $changes[$field] = ['from' => (bool) $role[$field], 'to' => $value];
                }
            }
            if ($changes === []) {
                return;
            }

            $sets = implode(', ', array_map(static fn (string $field): string => $field . ' = ?', array_keys($changes)));
            $values = array_map(static fn (array $change): int => $change['to'] ? 1 : 0, array_values($changes));
            $this->db->run("UPDATE roles SET $sets WHERE id = ?", [...$values, $role['id']]);
            $this->audit->record('role.updated', $actor, 'role', (string) $role['role_key'], (string) $role['name'], $changes);
        });

        return $this->index($request);
    }
}
