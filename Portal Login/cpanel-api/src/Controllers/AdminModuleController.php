<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\ModuleRepository;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/** Module settings (Pengaturan Modul): links, status, card text, and new modules. */
final class AdminModuleController
{
    /** @param list<string> $allowedHosts MODULE_URL_ALLOWED_HOSTS */
    public function __construct(
        private readonly Db $db,
        private readonly ModuleRepository $modules,
        private readonly AuditLogger $audit,
        private readonly bool $allowLocalHttp,
        private readonly array $allowedHosts,
    ) {
    }

    /** GET /v1/admin/modules */
    public function index(Request $request): array
    {
        $actor = MeController::actor($request);
        if (!$actor->canManageUsers && !Policy::canManageModules($actor)) {
            throw ApiException::forbidden('Menu ini khusus Owner dan Admin.', 'not_module_manager');
        }
        $canEdit = Policy::canManageModules($actor);
        $counts = $this->modules->userCounts();

        $adminRole = $this->db->one("SELECT can_manage_modules FROM roles WHERE role_key = 'admin'");

        return [
            'items' => array_map(static fn (array $module): array => [
                'key' => (string) $module['module_key'],
                'name' => (string) $module['name'],
                'description' => (string) $module['description'],
                'icon' => (string) $module['icon'],
                'url' => $canEdit ? $module['url'] : null,
                'status' => (string) $module['status'],
                'launchable' => ModuleRepository::isLaunchable($module),
                'sort_order' => (int) $module['sort_order'],
                'is_system' => (bool) $module['is_system'],
                'settings' => $module['settings'],
                'user_count' => $counts[$module['module_key']] ?? 0,
                'grantable' => Policy::canGrantModule($actor, (string) $module['module_key']),
                'updated_at' => Presenter::time($module['updated_at']),
            ], $this->modules->all()),
            'can_edit' => $canEdit,
            'can_create' => Policy::canCreateModules($actor),
            'icons' => ModuleRepository::ICONS,
            'statuses' => ModuleRepository::STATUSES,
            'url_allowed_hosts' => $this->allowedHosts,
            'admin_can_manage_modules' => $adminRole !== null && (bool) $adminRole['can_manage_modules'],
        ];
    }

    /** POST /v1/admin/modules — Owner only. */
    public function store(Request $request): array
    {
        $actor = MeController::actor($request);
        if (!Policy::canCreateModules($actor)) {
            throw ApiException::forbidden('Hanya Owner yang dapat menambah modul baru.', 'owner_only');
        }

        $validator = new Validator($request->json());
        $key = $validator->key('key', 'Kode modul');
        $name = $validator->text('name', 'Nama aplikasi', 2, 80);
        $description = $validator->text('description', 'Deskripsi', 0, 255, false) ?? '';
        $icon = $validator->enum('icon', 'Ikon', ModuleRepository::ICONS);
        $url = $validator->url('url', 'URL aplikasi', $this->allowLocalHttp, $this->allowedHosts);
        $status = $validator->enum('status', 'Status', ModuleRepository::STATUSES);
        $sortOrder = $validator->has('sort_order') ? $validator->int('sort_order', 'Urutan', 0, 9999) : null;
        if ($status === 'active' && $url === null) {
            $validator->fail('url', 'Isi URL aplikasi sebelum mengaktifkan modul.');
        }
        $validator->validate();

        if ($this->modules->findByKey((string) $key) !== null) {
            throw ApiException::validation(['key' => 'Kode modul sudah dipakai.']);
        }
        $sortOrder ??= (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM modules');

        $this->db->insert(
            'INSERT INTO modules (module_key, name, description, icon, url, status, sort_order, is_system) VALUES (?, ?, ?, ?, ?, ?, ?, 0)',
            [$key, $name, $description, $icon, $url, $status, $sortOrder]
        );
        $this->audit->record('module.created', $actor, 'module', (string) $key, (string) $name, ['status' => $status, 'url' => $url]);

        return $this->index($request);
    }

    /** PATCH /v1/admin/modules/{key} */
    public function update(Request $request, array $params): array
    {
        $actor = $this->editor($request);
        $module = $this->modules->findByKey($params['key']) ?? throw ApiException::notFound('Aplikasi tidak ditemukan.', 'module_not_found');

        $validator = new Validator($request->json());
        $columns = [];
        $settings = [];

        if ($validator->has('name')) {
            $columns['name'] = $validator->text('name', 'Nama aplikasi', 2, 80);
        }
        if ($validator->has('description')) {
            $columns['description'] = $validator->text('description', 'Deskripsi', 0, 255, false) ?? '';
        }
        if ($validator->has('icon')) {
            $columns['icon'] = $validator->enum('icon', 'Ikon', ModuleRepository::ICONS);
        }
        if ($validator->has('url')) {
            $columns['url'] = $validator->url('url', 'URL aplikasi', $this->allowLocalHttp, $this->allowedHosts);
        }
        if ($validator->has('status')) {
            $columns['status'] = $validator->enum('status', 'Status', ModuleRepository::STATUSES);
        }
        if ($validator->has('sort_order')) {
            $columns['sort_order'] = $validator->int('sort_order', 'Urutan', 0, 9999);
        }
        if ($validator->has('open_in_new_tab')) {
            $settings['open_in_new_tab'] = $validator->bool('open_in_new_tab', 'Buka di tab baru');
        }
        if ($validator->has('notice')) {
            $settings['notice'] = $validator->text('notice', 'Catatan kartu', 0, 160, false);
        }

        $finalStatus = array_key_exists('status', $columns) ? $columns['status'] : $module['status'];
        $finalUrl = array_key_exists('url', $columns) ? $columns['url'] : $module['url'];
        if ($finalStatus === 'active' && ($finalUrl === null || $finalUrl === '')) {
            $validator->fail('url', 'Isi URL aplikasi sebelum mengaktifkan modul.');
        }
        $validator->validate();

        $changes = [];
        foreach ($columns as $column => $value) {
            if ($value !== $module[$column] && !($column === 'sort_order' && (int) $value === (int) $module[$column])) {
                $changes[$column] = ['from' => $module[$column], 'to' => $value];
            }
        }
        foreach ($settings as $key => $value) {
            if ($value !== $module['settings'][$key]) {
                $changes[$key] = ['from' => $module['settings'][$key], 'to' => $value];
            }
        }

        if ($changes !== []) {
            $this->db->transaction(function () use ($module, $columns, $settings, $changes, $actor): void {
                $changedColumns = array_intersect_key($columns, $changes);
                if ($changedColumns !== []) {
                    $sets = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($changedColumns)));
                    $this->db->run("UPDATE modules SET $sets WHERE id = ?", [...array_values($changedColumns), $module['id']]);
                }
                foreach (array_intersect_key($settings, $changes) as $key => $value) {
                    $this->modules->saveSetting((int) $module['id'], $key, $value, $actor->id);
                }
                $this->audit->record('module.updated', $actor, 'module', (string) $module['module_key'], (string) ($columns['name'] ?? $module['name']), $changes);
            });
        }

        return $this->index($request);
    }

    /** DELETE /v1/admin/modules/{key} — Owner only, and never the five built-in modules. */
    public function destroy(Request $request, array $params): array
    {
        $actor = MeController::actor($request);
        if (!Policy::canCreateModules($actor)) {
            throw ApiException::forbidden('Hanya Owner yang dapat menghapus modul.', 'owner_only');
        }
        $module = $this->modules->findByKey($params['key']) ?? throw ApiException::notFound('Aplikasi tidak ditemukan.', 'module_not_found');
        if ((bool) $module['is_system']) {
            throw ApiException::conflict('Modul bawaan tidak bisa dihapus. Ubah statusnya menjadi "Belum Tersedia" jika ingin menyembunyikan tombolnya.', 'system_module');
        }

        $this->db->run('DELETE FROM modules WHERE id = ?', [$module['id']]);
        $this->audit->record('module.deleted', $actor, 'module', (string) $module['module_key'], (string) $module['name']);

        return $this->index($request);
    }

    private function editor(Request $request): Actor
    {
        $actor = MeController::actor($request);
        if (!Policy::canManageModules($actor)) {
            throw ApiException::forbidden('Anda belum diizinkan Owner untuk mengubah pengaturan modul.', 'not_module_manager');
        }

        return $actor;
    }
}
