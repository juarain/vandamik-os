<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Auth\LinkTokens;
use VanDamik\Api\Auth\SessionStore;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\ModuleRepository;
use VanDamik\Api\Domain\OutletRepository;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\RoleRepository;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;
use VanDamik\Api\Mail\Mailer;
use VanDamik\Api\Mail\Messages;

/** User management for Owners and Admins (Manajemen Pengguna). */
final class AdminUserController
{
    private const STATUSES = ['invited', 'active', 'inactive'];

    public function __construct(
        private readonly Db $db,
        private readonly UserRepository $users,
        private readonly RoleRepository $roles,
        private readonly ModuleRepository $modules,
        private readonly OutletRepository $outlets,
        private readonly AuditLogger $audit,
        private readonly LinkTokens $links,
        private readonly SessionStore $sessions,
        private readonly Mailer $mailer,
        private readonly string $portalUrl,
    ) {
    }

    /** GET /v1/admin/users?q=&role=&status=&page=&per_page= */
    public function index(Request $request): array
    {
        $actor = $this->manager($request);

        $query = $request->query('q');
        $query = $query !== null ? mb_substr($query, 0, 100) : null;
        $role = $request->query('role');
        $role = ($role !== null && preg_match('/^[a-z][a-z0-9_]{1,31}$/', $role) === 1) ? $role : null;
        $status = $request->query('status');
        $status = in_array($status, self::STATUSES, true) ? $status : null;
        $page = max(1, min(10000, (int) ($request->query('page') ?? 1)));
        $perPage = max(5, min(50, (int) ($request->query('per_page') ?? 20)));

        $outlet = $request->query('outlet');
        $outlet = $outlet !== null && ctype_digit($outlet) ? (int) $outlet : null;
        $scope = $actor->fullAccess ? null : $this->outlets->idsForActor($actor);

        $result = $this->users->search($query, $role, $status, $page, $perPage, $outlet, $scope);
        $names = array_column($this->outlets->all(), 'name', 'id');

        return [
            'items' => array_map(fn (array $row): array => Presenter::user($row) + [
                'module_count' => (int) $row['module_count'],
                'manageable' => Policy::canManageUser($actor, $row),
                'outlets' => (bool) $row['full_access'] ? [] : array_values(array_filter(array_map(static fn (int $id): ?string => $names[$id] ?? null, $this->outlets->idsForUser((int) $row['id'])))),
            ], $result['items']),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $result['total'],
            'total_pages' => max(1, (int) ceil($result['total'] / $perPage)),
        ];
    }

    /** GET /v1/admin/users/{id} */
    public function show(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $target = $this->target((int) $params['id']);
        if (!(bool) $target['full_access'] && (int) $target['id'] !== $actor->id && !$this->sharesOutlet($actor, (int) $target['id'])) {
            throw ApiException::notFound('Pengguna tidak ditemukan.', 'user_not_found');
        }

        return $this->detail($actor, $target);
    }

    /** POST /v1/admin/users — invite a new user: creates the account and a one-time activation link. */
    public function store(Request $request): array
    {
        $actor = $this->manager($request);
        $validator = new Validator($request->json());
        $email = $validator->email('email');
        $fullName = $validator->text('full_name', 'Nama lengkap', 2, 120);
        $jobTitle = $validator->text('job_title', 'Jabatan', 0, 80, false);
        $roleKey = $validator->key('role', 'Role');
        $moduleKeys = $validator->has('modules') ? $validator->keyList('modules', 'Aplikasi') : [];
        $wantedOutlets = $validator->has('outlets') ? self::idList($request->json()['outlets'], $validator) : null;
        $validator->validate();

        $role = $this->roles->findByKey((string) $roleKey);
        if ($role === null) {
            throw ApiException::validation(['role' => 'Role tidak ditemukan.']);
        }
        if (!Policy::canAssignRole($actor, $role)) {
            throw ApiException::forbidden('Anda tidak berwenang memberikan role ' . $role['name'] . '.', 'role_not_assignable');
        }
        $moduleIds = $this->resolveModules((array) $moduleKeys);
        foreach (array_keys($moduleIds) as $moduleKey) {
            if (!Policy::canGrantModule($actor, $moduleKey)) {
                throw ApiException::forbidden('Anda hanya dapat memberikan akses ke aplikasi yang juga Anda miliki.', 'module_not_grantable');
            }
        }
        if ((bool) $role['full_access']) {
            $moduleIds = []; // Owners can open everything; no per-app rows needed.
        }
        $outletIds = (bool) $role['full_access'] ? [] : $this->resolveOutlets($actor, $wantedOutlets);
        if ($this->users->findByEmail((string) $email) !== null) {
            throw ApiException::conflict('Email ini sudah terdaftar di Van Damik OS.', 'email_exists');
        }

        $result = $this->db->transaction(function () use ($actor, $email, $fullName, $jobTitle, $role, $moduleIds, $outletIds): array {
            try {
                $userId = $this->db->insert(
                    "INSERT INTO app_users (email, full_name, job_title, role_id, status, invited_by) VALUES (?, ?, ?, ?, 'invited', ?)",
                    [$email, $fullName, $jobTitle, $role['id'], $actor->id]
                );
            } catch (\PDOException $e) {
                if (Db::isDuplicateKey($e)) {
                    throw ApiException::conflict('Email ini sudah terdaftar di Van Damik OS.', 'email_exists');
                }
                throw $e;
            }
            foreach ($moduleIds as $moduleId) {
                $this->db->run('INSERT INTO user_module_permissions (user_id, module_id, granted_by) VALUES (?, ?, ?)', [$userId, $moduleId, $actor->id]);
            }

            $this->outlets->replace($userId, $outletIds, $actor->id);

            $token = $this->links->issue('activation', $userId, LinkTokens::ACTIVATION_TTL, $actor->id);

            return ['id' => $userId, 'token' => $token];
        });

        $target = $this->target($result['id']);
        $delivery = $this->deliverInvitation($actor, $target, $result['token']);
        $this->audit->record(
            'user.invited',
            $actor,
            'user',
            $result['id'],
            $fullName . ' <' . $email . '>',
            ['role' => $role['role_key'], 'modules' => array_keys($moduleIds), 'outlets' => $outletIds, 'email_sent' => $delivery['email_sent']]
        );

        return ['mode' => 'invited'] + $delivery + $this->detail($actor, $target);
    }

    /** PATCH /v1/admin/users/{id} — name and job title. */
    public function update(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $target = $this->manageableTarget($actor, (int) $params['id']);

        $validator = new Validator($request->json());
        $changes = [];
        if ($validator->has('full_name')) {
            $fullName = $validator->text('full_name', 'Nama lengkap', 2, 120);
            if ($fullName !== null && $fullName !== $target['full_name']) {
                $changes['full_name'] = ['from' => $target['full_name'], 'to' => $fullName];
            }
        }
        if ($validator->has('job_title')) {
            $jobTitle = $validator->text('job_title', 'Jabatan', 0, 80, false);
            if ($jobTitle !== $target['job_title']) {
                $changes['job_title'] = ['from' => $target['job_title'], 'to' => $jobTitle];
            }
        }
        $validator->validate();

        if ($changes !== []) {
            $sets = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($changes)));
            $values = array_map(static fn (array $change): mixed => $change['to'], array_values($changes));
            $this->db->run("UPDATE app_users SET $sets WHERE id = ?", [...$values, $target['id']]);
            $label = ($changes['full_name']['to'] ?? $target['full_name']) . ' <' . $target['email'] . '>';
            $this->audit->record('user.profile_updated', $actor, 'user', (int) $target['id'], $label, $changes);
        }

        return $this->detail($actor, $this->target((int) $target['id']));
    }

    /** PUT /v1/admin/users/{id}/role */
    public function changeRole(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $validator = new Validator($request->json());
        $roleKey = $validator->key('role', 'Role');
        $validator->validate();

        $this->db->transaction(function () use ($actor, $params, $roleKey): void {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            $role = $this->roles->findByKey((string) $roleKey);
            if ($role === null) {
                throw ApiException::validation(['role' => 'Role tidak ditemukan.']);
            }
            if (!Policy::canAssignRole($actor, $role)) {
                throw ApiException::forbidden('Anda tidak berwenang memberikan role ' . $role['name'] . '.', 'role_not_assignable');
            }
            if ($role['role_key'] === $target['role_key']) {
                return;
            }
            if ($target['role_key'] === 'owner' && $target['status'] === 'active') {
                $this->assertAnotherActiveOwner();
            }

            $this->db->run('UPDATE app_users SET role_id = ? WHERE id = ?', [$role['id'], $target['id']]);
            $this->audit->record(
                'user.role_changed',
                $actor,
                'user',
                (int) $target['id'],
                $target['full_name'] . ' <' . $target['email'] . '>',
                ['from' => $target['role_key'], 'to' => $role['role_key']]
            );
        });

        return $this->detail($actor, $this->target((int) $params['id']));
    }

    /** PUT /v1/admin/users/{id}/permissions — body: {"modules": ["pos", "stock_input"]} (the full new set). */
    public function updatePermissions(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $validator = new Validator($request->json());
        $desired = $validator->keyList('modules', 'Aplikasi');
        $validator->validate();

        $this->db->transaction(function () use ($actor, $params, $desired): void {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            if ((bool) $target['full_access']) {
                throw ApiException::conflict('Owner selalu memiliki akses penuh ke semua aplikasi.', 'full_access_role');
            }

            $desiredIds = $this->resolveModules((array) $desired);
            $current = $this->users->moduleKeys((int) $target['id']);
            $grant = array_values(array_diff(array_keys($desiredIds), $current));
            $revoke = array_values(array_diff($current, array_keys($desiredIds)));

            foreach ([...$grant, ...$revoke] as $moduleKey) {
                if (!Policy::canGrantModule($actor, $moduleKey)) {
                    throw ApiException::forbidden('Anda hanya dapat mengubah akses aplikasi yang juga Anda miliki.', 'module_not_grantable');
                }
            }

            $label = $target['full_name'] . ' <' . $target['email'] . '>';
            $revokeIds = $this->modules->idsByKeys($revoke);
            foreach ($revoke as $moduleKey) {
                $this->db->run('DELETE FROM user_module_permissions WHERE user_id = ? AND module_id = ?', [$target['id'], $revokeIds[$moduleKey]]);
                $this->audit->record('permission.revoked', $actor, 'user', (int) $target['id'], $label, ['module' => $moduleKey]);
            }
            foreach ($grant as $moduleKey) {
                $this->db->run('INSERT INTO user_module_permissions (user_id, module_id, granted_by) VALUES (?, ?, ?)', [$target['id'], $desiredIds[$moduleKey], $actor->id]);
                $this->audit->record('permission.granted', $actor, 'user', (int) $target['id'], $label, ['module' => $moduleKey]);
            }
        });

        return $this->detail($actor, $this->target((int) $params['id']));
    }

    /** PUT /v1/admin/users/{id}/outlets — body: {"outlets": [1, 2]} (the full new set). */
    public function updateOutlets(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $validator = new Validator($request->json());
        $wanted = self::idList($request->json()['outlets'] ?? null, $validator);
        $validator->validate();

        $this->db->transaction(function () use ($actor, $params, $wanted): void {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            if ((bool) $target['full_access']) {
                throw ApiException::conflict('Owner selalu dapat membuka semua cabang.', 'full_access_role');
            }
            $before = $this->outlets->idsForUser((int) $target['id']);
            // Outlets this manager may not touch stay as they were.
            $keep = array_values(array_diff($before, $this->outlets->idsForActor($actor)));
            $after = array_values(array_unique([...$keep, ...$this->resolveOutlets($actor, $wanted, $keep !== [])]));
            sort($after);
            if ($after === $before) {
                return;
            }
            $this->assertNoOpenWork((int) $target['id'], array_values(array_diff($before, $after)), 'Pengguna ini masih punya absensi atau kasir terbuka di cabang yang dilepas. Selesaikan dulu.');
            $this->outlets->replace((int) $target['id'], $after, $actor->id);
            $this->audit->record('user.outlets_changed', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>', ['from' => $before, 'to' => $after]);
        });

        return $this->detail($actor, $this->target((int) $params['id']));
    }

    /** POST /v1/admin/users/{id}/deactivate — blocks every app at once and signs the user out on all devices. */
    public function deactivate(Request $request, array $params): array
    {
        $actor = $this->manager($request);

        $this->db->transaction(function () use ($actor, $params): void {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            if ($target['status'] === 'inactive') {
                return;
            }
            if ($target['role_key'] === 'owner' && $target['status'] === 'active') {
                $this->assertAnotherActiveOwner();
            }
            $this->db->run("UPDATE app_users SET status = 'inactive', deactivated_at = UTC_TIMESTAMP() WHERE id = ?", [$target['id']]);
            $ended = $this->sessions->revokeAllForUser((int) $target['id'], 'deactivated');
            $this->links->cancelAllForUser((int) $target['id']);
            $this->audit->record('user.deactivated', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>', ['sessions_ended' => $ended]);
        });

        return ['warning' => null] + $this->detail($actor, $this->target((int) $params['id']));
    }

    /** POST /v1/admin/users/{id}/reactivate — a user who never activated gets a fresh activation link. */
    public function reactivate(Request $request, array $params): array
    {
        $actor = $this->manager($request);

        $token = $this->db->transaction(function () use ($actor, $params): ?string {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            if ($target['status'] !== 'inactive') {
                return null;
            }
            $hasPassword = $target['password_hash'] !== null;
            $this->db->run(
                'UPDATE app_users SET status = ?, deactivated_at = NULL, failed_logins = 0, locked_until = NULL WHERE id = ?',
                [$hasPassword ? 'active' : 'invited', $target['id']]
            );
            $this->audit->record('user.reactivated', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>');

            return $hasPassword ? null : $this->links->issue('activation', (int) $target['id'], LinkTokens::ACTIVATION_TTL, $actor->id);
        });

        $target = $this->target((int) $params['id']);
        $delivery = $token !== null ? $this->deliverInvitation($actor, $target, $token) : [];

        return ['warning' => null] + $delivery + $this->detail($actor, $target);
    }

    /** POST /v1/admin/users/{id}/resend-invitation — new activation link (the old one stops working). */
    public function resendInvitation(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $target = $this->manageableTarget($actor, (int) $params['id']);
        if ($target['status'] !== 'invited') {
            throw ApiException::conflict('Link aktivasi hanya bisa dibuat untuk pengguna yang belum aktif.', 'not_invited');
        }
        $token = $this->links->issue('activation', (int) $target['id'], LinkTokens::ACTIVATION_TTL, $actor->id);
        $delivery = $this->deliverInvitation($actor, $target, $token);
        $this->audit->record('user.invitation_resent', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>', ['email_sent' => $delivery['email_sent']]);

        return $delivery + $this->detail($actor, $this->target((int) $target['id']));
    }

    /** POST /v1/admin/users/{id}/password-reset — one-time link (24 hours) to share with the user. */
    public function passwordResetLink(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $target = $this->manageableTarget($actor, (int) $params['id']);
        if ($target['status'] !== 'active') {
            throw ApiException::conflict('Link reset password hanya untuk pengguna yang aktif. Untuk pengguna baru, gunakan link aktivasi.', 'not_active');
        }
        $token = $this->links->issue('password_reset', (int) $target['id'], LinkTokens::RESET_TTL_ADMIN, $actor->id);
        $link = $this->link('/reset-password', $token);
        [$subject, $body] = Messages::passwordReset((string) $target['full_name'], $link, '24 jam');
        $sent = $this->mailer->enabled() && $this->mailer->send((string) $target['email'], $subject, $body);
        $this->audit->record('auth.password_reset_link_created', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>', ['email_sent' => $sent]);

        return [
            'reset_link' => $link,
            'email_sent' => $sent,
            'link_expires_at' => Presenter::time($this->links->pendingExpiry((int) $target['id'], 'password_reset')),
        ] + $this->detail($actor, $this->target((int) $target['id']));
    }

    /** POST /v1/admin/users/{id}/sign-out — ends the user's sessions on every device (e.g. a lost phone). */
    public function signOutEverywhere(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $target = $this->manageableTarget($actor, (int) $params['id']);
        $ended = $this->sessions->revokeAllForUser((int) $target['id'], 'admin_signout');
        $this->audit->record('auth.sessions_revoked', $actor, 'user', (int) $target['id'], $target['full_name'] . ' <' . $target['email'] . '>', ['sessions_ended' => $ended]);

        return ['sessions_ended' => $ended] + $this->detail($actor, $this->target((int) $target['id']));
    }

    /**
     * DELETE /v1/admin/users/{id}
     *
     * An invitation that was never accepted simply disappears. Everyone else is removed from the active data:
     * the account can never sign in again, its email becomes free, and app access and outlets are taken away.
     * Transactions, attendance, payslips and the activity log keep their own copy of the name, and the
     * (now anonymous) row stays so those records still point to an existing id.
     */
    public function destroy(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $this->db->transaction(function () use ($actor, $params): void {
            $target = $this->manageableTarget($actor, (int) $params['id'], true);
            $id = (int) $target['id'];
            $label = $target['full_name'] . ' <' . $target['email'] . '>';
            if ($target['status'] === 'invited' && $target['password_hash'] === null && !$this->hasEmployee($id)) {
                $this->db->run('DELETE FROM app_users WHERE id = ?', [$id]);
                $this->audit->record('user.invitation_cancelled', $actor, 'user', $id, $label);

                return;
            }
            if ($target['role_key'] === 'owner' && $target['status'] === 'active') {
                $this->assertAnotherActiveOwner();
            }
            $this->assertNoOpenWork($id, null, 'Pengguna ini masih punya absensi atau kasir yang terbuka. Tutup dulu, lalu hapus.');
            $ended = $this->sessions->revokeAllForUser($id, 'deleted');
            $this->links->cancelAllForUser($id);
            $this->db->run('DELETE FROM user_module_permissions WHERE user_id = ?', [$id]);
            $this->db->run('DELETE FROM user_outlets WHERE user_id = ?', [$id]);
            $this->db->run(
                "UPDATE app_users SET status = 'inactive', email = ?, password_hash = NULL, avatar_url = NULL, deactivated_at = COALESCE(deactivated_at, UTC_TIMESTAMP()), deleted_at = UTC_TIMESTAMP() WHERE id = ?",
                ['dihapus-' . $id . '@dihapus.invalid', $id]
            );
            if ($this->hasEmployee($id)) {
                $this->db->run("UPDATE hr_employees SET status = 'inactive', deleted_at = UTC_TIMESTAMP(), deleted_by_name = ? WHERE user_id = ? AND deleted_at IS NULL", [$actor->fullName, $id]);
            }
            $this->audit->record('user.deleted', $actor, 'user', $id, $label, ['role' => $target['role_key'], 'sessions_ended' => $ended]);
        });

        return ['deleted' => true];
    }

    /** Is this person an employee in Van Damik Karyawan? (false when that app is not installed) */
    private function hasEmployee(int $userId): bool
    {
        try {
            return (int) $this->db->scalar('SELECT COUNT(*) FROM hr_employees WHERE user_id = ? AND deleted_at IS NULL', [$userId]) > 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /** @param list<int>|null $outletIds only these outlets; null = every outlet */
    private function assertNoOpenWork(int $userId, ?array $outletIds, string $message): void
    {
        if ($outletIds === []) {
            return;
        }
        $where = $outletIds === null ? '' : ' AND outlet_id IN (' . implode(',', array_map('intval', $outletIds)) . ')';
        foreach (["SELECT COUNT(*) FROM hr_attendance WHERE status = 'open' AND user_id = ?", "SELECT COUNT(*) FROM pos_shifts WHERE status = 'open' AND cashier_id = ?"] as $sql) {
            try {
                $open = (int) $this->db->scalar($sql . $where, [$userId]);
            } catch (\PDOException) {
                continue; // that app is not installed
            }
            if ($open > 0) {
                throw ApiException::conflict($message, 'open_work');
            }
        }
    }

    /** @return list<int>|null */
    private static function idList(mixed $value, Validator $validator): ?array
    {
        $ok = is_array($value) && array_is_list($value) && count($value) <= 200 && array_filter($value, static fn (mixed $x): bool => !is_int($x) || $x < 1) === [];
        if (!$ok) {
            $validator->fail('outlets', 'Cabang tidak valid.');

            return null;
        }

        return array_values(array_unique($value));
    }

    /**
     * Checks that the manager may hand out these outlets. Nothing chosen: the only outlet there is.
     *
     * @param list<int>|null $wanted
     * @return list<int>
     */
    private function resolveOutlets(Actor $actor, ?array $wanted, bool $mayBeEmpty = false): array
    {
        $mine = $this->outlets->idsForActor($actor);
        if ($wanted === null && count($mine) === 1) {
            return $mine;
        }
        if ($wanted === null || ($wanted === [] && !$mayBeEmpty)) {
            throw ApiException::validation(['outlets' => 'Pilih minimal satu cabang.']);
        }
        if (array_diff($wanted, $mine) !== []) {
            throw ApiException::forbidden('Anda hanya dapat menempatkan pengguna di cabang yang Anda kelola.', 'outlet_not_grantable');
        }

        return $wanted;
    }

    /** @return array<string, mixed> */
    private function detail(Actor $actor, array $target): array
    {
        $granted = $this->users->moduleKeys((int) $target['id']);
        $fullAccess = (bool) $target['full_access'];
        $manageable = Policy::canManageUser($actor, $target);

        $permissions = array_map(static fn (array $module): array => [
            'key' => (string) $module['module_key'],
            'name' => (string) $module['name'],
            'icon' => (string) $module['icon'],
            'status' => (string) $module['status'],
            'granted' => $fullAccess || in_array($module['module_key'], $granted, true),
            'editable' => $manageable && !$fullAccess && Policy::canGrantModule($actor, (string) $module['module_key']),
        ], $this->modules->all());

        $assignableRoles = $manageable ? array_values(array_map(
            static fn (array $role): array => ['key' => (string) $role['role_key'], 'name' => (string) $role['name'], 'description' => $role['description']],
            array_filter($this->roles->all(), static fn (array $role): bool => Policy::canAssignRole($actor, $role))
        )) : [];

        $userOutlets = $this->outlets->idsForUser((int) $target['id']);
        $mine = $this->outlets->idsForActor($actor);
        $outlets = array_map(static fn (array $o): array => [
            'id' => (int) $o['id'],
            'name' => (string) $o['name'],
            'status' => (string) $o['status'],
            'granted' => $fullAccess || in_array((int) $o['id'], $userOutlets, true),
            'editable' => $manageable && !$fullAccess && in_array((int) $o['id'], $mine, true),
        ], $this->outlets->all());

        $activity = $this->db->all(
            "(SELECT * FROM audit_logs WHERE actor_user_id = ? ORDER BY id DESC LIMIT 20)
             UNION
             (SELECT * FROM audit_logs WHERE target_type = 'user' AND target_id = ? ORDER BY id DESC LIMIT 20)
             ORDER BY id DESC LIMIT 20",
            [$target['id'], (string) $target['id']]
        );

        return [
            'user' => Presenter::user($target) + ['invited_by' => $target['invited_by'] !== null ? (int) $target['invited_by'] : null],
            'login' => [
                'has_password' => $target['password_hash'] !== null,
                'active_sessions' => $this->sessions->countActive((int) $target['id']),
                'invitation_expires_at' => $target['status'] === 'invited' ? Presenter::time($this->links->pendingExpiry((int) $target['id'], 'activation')) : null,
                'locked_until' => Presenter::time($target['locked_until'] ?? null),
            ],
            'manageable' => $manageable,
            'is_self' => (int) $target['id'] === $actor->id,
            'permissions' => $permissions,
            'outlets' => $outlets,
            'assignable_roles' => $assignableRoles,
            'activity' => array_map([Presenter::class, 'audit'], $activity),
        ];
    }

    private function manager(Request $request): Actor
    {
        $actor = MeController::actor($request);
        if (!$actor->canManageUsers) {
            throw ApiException::forbidden('Menu ini khusus Owner dan Admin.', 'not_user_manager');
        }

        return $actor;
    }

    /** @return array<string, mixed> */
    private function target(int $id, bool $forUpdate = false): array
    {
        return $this->users->findById($id, $forUpdate) ?? throw ApiException::notFound('Pengguna tidak ditemukan.', 'user_not_found');
    }

    /** @return array<string, mixed> */
    private function manageableTarget(Actor $actor, int $id, bool $forUpdate = false): array
    {
        $target = $this->target($id, $forUpdate);
        if ((int) $target['id'] === $actor->id) {
            throw ApiException::forbidden('Anda tidak dapat mengubah role, status, atau hak akses akun Anda sendiri.', 'self_change_forbidden');
        }
        if (!Policy::canManageUser($actor, $target) || !$this->sharesOutlet($actor, $id)) {
            throw ApiException::forbidden('Anda tidak berwenang mengubah pengguna ini.', 'user_not_manageable');
        }

        return $target;
    }

    /** An Admin only manages people of their own outlets (or people who were not placed anywhere yet). */
    private function sharesOutlet(Actor $actor, int $userId): bool
    {
        if ($actor->fullAccess) {
            return true;
        }
        $theirs = $this->outlets->idsForUser($userId);

        return $theirs === [] || array_intersect($theirs, $this->outlets->idsForActor($actor)) !== [];
    }

    private function assertAnotherActiveOwner(): void
    {
        if ($this->users->countActiveOwners(true) <= 1) {
            throw ApiException::conflict('Harus selalu ada minimal satu Owner aktif. Jadikan pengguna lain Owner terlebih dahulu.', 'last_owner');
        }
    }

    /**
     * @param list<string> $moduleKeys
     * @return array<string, int>
     */
    private function resolveModules(array $moduleKeys): array
    {
        $ids = $this->modules->idsByKeys($moduleKeys);
        $unknown = array_diff($moduleKeys, array_keys($ids));
        if ($unknown !== []) {
            throw ApiException::validation(['modules' => 'Aplikasi tidak dikenal: ' . implode(', ', $unknown)]);
        }

        return $ids;
    }

    /**
     * Emails the activation link when email is set up, and always returns the link so the Admin
     * can also send it by WhatsApp. The link is only shown here, right after it was created.
     *
     * @param array<string, mixed> $target
     * @return array{invite_link: string, email_sent: bool, link_expires_at: ?string}
     */
    private function deliverInvitation(Actor $actor, array $target, string $token): array
    {
        $link = $this->link('/aktivasi-akun', $token);
        $sent = false;
        if ($this->mailer->enabled()) {
            [$subject, $body] = Messages::invitation((string) $target['full_name'], $actor->fullName, (string) $target['role_name'], $link);
            $sent = $this->mailer->send((string) $target['email'], $subject, $body);
        }

        return [
            'invite_link' => $link,
            'email_sent' => $sent,
            'link_expires_at' => Presenter::time($this->links->pendingExpiry((int) $target['id'], 'activation')),
        ];
    }

    private function link(string $path, string $token): string
    {
        return rtrim($this->portalUrl, '/') . $path . '?token=' . $token;
    }
}
