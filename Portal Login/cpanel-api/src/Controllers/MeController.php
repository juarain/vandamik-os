<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Auth\Passwords;
use VanDamik\Api\Auth\SessionStore;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Avatars;
use VanDamik\Api\Domain\ModuleRepository;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/** Endpoints about the signed-in user themself. */
final class MeController
{
    public function __construct(
        private readonly Db $db,
        private readonly UserRepository $users,
        private readonly ModuleRepository $modules,
        private readonly AuditLogger $audit,
        private readonly SessionStore $sessions,
        private readonly Avatars $avatars,
    ) {
    }

    /** GET /v1/me — everything the portal needs to render: profile, role, capabilities, apps. */
    public function show(Request $request): array
    {
        $actor = self::actor($request);

        return $this->snapshot($actor, $this->users->findById($actor->id) ?? $actor->row);
    }

    /** PATCH /v1/me — users may change their own display name, nothing else. */
    public function update(Request $request): array
    {
        $actor = self::actor($request);
        $validator = new Validator($request->json());
        $fullName = $validator->text('full_name', 'Nama lengkap', 2, 120);
        $validator->validate();

        if ($fullName !== $actor->fullName) {
            $this->db->run('UPDATE app_users SET full_name = ? WHERE id = ?', [$fullName, $actor->id]);
            $this->audit->record(
                'profile.updated',
                $actor,
                'user',
                $actor->id,
                $fullName . ' <' . $actor->email . '>',
                ['full_name' => ['from' => $actor->fullName, 'to' => $fullName]]
            );
        }

        return $this->snapshot($actor, $this->users->findById($actor->id) ?? $actor->row);
    }

    /** POST /v1/me/password {current_password, new_password} — other devices are signed out. */
    public function changePassword(Request $request): array
    {
        $actor = self::actor($request);
        $input = $request->json();
        $row = $this->users->findById($actor->id) ?? throw ApiException::unauthorized('session_invalid', 'Sesi tidak valid.');
        if (!Passwords::verify(is_string($input['current_password'] ?? null) ? $input['current_password'] : '', $row['password_hash'])) {
            throw ApiException::validation(['current_password' => 'Password saat ini salah.']);
        }
        $problem = Passwords::problem($input['new_password'] ?? null, $actor->email, $actor->fullName);
        if ($problem !== null) {
            throw ApiException::validation(['new_password' => $problem]);
        }
        if (Passwords::verify((string) $input['new_password'], $row['password_hash'])) {
            throw ApiException::validation(['new_password' => 'Password baru harus berbeda dari password lama.']);
        }
        $this->db->run('UPDATE app_users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP() WHERE id = ?', [Passwords::hash((string) $input['new_password']), $actor->id]);
        $ended = $this->sessions->revokeAllForUser($actor->id, 'password_changed', $actor->sessionId);
        $this->audit->record('auth.password_changed', $actor, 'user', $actor->id, $actor->label(), ['other_sessions_ended' => $ended]);

        return ['changed' => true, 'other_sessions_ended' => $ended];
    }

    /** POST /v1/me/avatar {image: "data:image/jpeg;base64,…"} — the photo is re-drawn on the server. */
    public function uploadAvatar(Request $request): array
    {
        $actor = self::actor($request);
        $input = $request->json();
        $url = $this->avatars->store($actor->id, is_string($input['image'] ?? null) ? $input['image'] : '');
        $old = $this->users->findById($actor->id)['avatar_url'] ?? null;
        $this->db->run('UPDATE app_users SET avatar_url = ? WHERE id = ?', [$url, $actor->id]);
        $this->avatars->delete(is_string($old) ? $old : null);
        $this->audit->record('profile.photo_updated', $actor, 'user', $actor->id, $actor->label());

        return $this->snapshot($actor, $this->users->findById($actor->id) ?? $actor->row);
    }

    /** DELETE /v1/me/avatar */
    public function deleteAvatar(Request $request): array
    {
        $actor = self::actor($request);
        $old = $this->users->findById($actor->id)['avatar_url'] ?? null;
        $this->db->run('UPDATE app_users SET avatar_url = NULL WHERE id = ?', [$actor->id]);
        $this->avatars->delete(is_string($old) ? $old : null);

        return $this->snapshot($actor, $this->users->findById($actor->id) ?? $actor->row);
    }

    /**
     * GET /v1/me/modules/{key}/launch — the only way the portal learns a module's
     * link. Checked fresh against the database on every click.
     */
    public function launch(Request $request, array $params): array
    {
        $actor = self::actor($request);
        $module = $this->modules->findByKey($params['key']);
        if ($module === null) {
            throw ApiException::notFound('Aplikasi tidak ditemukan.', 'module_not_found');
        }
        if (!$actor->hasModule((string) $module['module_key'])) {
            $this->audit->record('access.denied', $actor, 'module', (string) $module['module_key'], (string) $module['name'], ['reason' => 'no_permission']);
            throw ApiException::forbidden('Anda tidak memiliki akses ke ' . $module['name'] . '. Hubungi Owner atau Admin.', 'module_forbidden');
        }
        if (!ModuleRepository::isLaunchable($module)) {
            throw ApiException::conflict($module['name'] . ' belum tersedia saat ini.', 'module_unavailable');
        }

        return [
            'key' => $module['module_key'],
            'name' => $module['name'],
            'url' => $module['url'],
            'open_in_new_tab' => (bool) $module['settings']['open_in_new_tab'],
        ];
    }

    /** @param array<string, mixed> $row */
    private function snapshot(Actor $actor, array $row): array
    {
        $visible = array_values(array_filter(
            $this->modules->all(),
            static fn (array $module): bool => $actor->hasModule((string) $module['module_key'])
        ));

        return [
            'user' => Presenter::user($row),
            'capabilities' => [
                'full_access' => $actor->fullAccess,
                'manage_users' => $actor->canManageUsers,
                'manage_modules' => Policy::canManageModules($actor),
                'create_modules' => Policy::canCreateModules($actor),
                'manage_roles' => Policy::canManageRoles($actor),
                'view_audit_log' => Policy::canViewAuditLog($actor),
            ],
            'modules' => array_map(static fn (array $module): array => [
                'key' => (string) $module['module_key'],
                'name' => (string) $module['name'],
                'description' => (string) $module['description'],
                'icon' => (string) $module['icon'],
                // "active" without a link is shown as coming soon — never as a dead button.
                'status' => ModuleRepository::isLaunchable($module) ? 'active' : ($module['status'] === 'active' ? 'coming_soon' : (string) $module['status']),
                'notice' => is_string($module['settings']['notice']) ? $module['settings']['notice'] : null,
                'open_in_new_tab' => (bool) $module['settings']['open_in_new_tab'],
            ], $visible),
        ];
    }

    public static function actor(Request $request): Actor
    {
        return $request->actor ?? throw ApiException::unauthorized('unauthenticated', 'Sesi tidak ditemukan. Silakan masuk kembali.');
    }
}
