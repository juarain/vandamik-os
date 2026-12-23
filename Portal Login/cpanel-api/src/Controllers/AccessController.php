<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Domain\ModuleRepository;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/**
 * GET /v1/access/check?module=pos — for the destination apps (POS, Cashflow…).
 *
 * Each app forwards the visitor's session token (Bearer) and gets a yes/no back, so
 * apps enforce access themselves instead of trusting that the portal hid a card.
 */
final class AccessController
{
    public function __construct(private readonly ModuleRepository $modules)
    {
    }

    public function check(Request $request): array
    {
        $actor = MeController::actor($request);
        $moduleKey = $request->query('module');
        if ($moduleKey === null || preg_match('/^[a-z][a-z0-9_]{1,31}$/', $moduleKey) !== 1) {
            throw ApiException::badRequest('Parameter module wajib diisi, contoh: ?module=pos', 'module_required');
        }

        $module = $this->modules->findByKey($moduleKey);
        if ($module === null) {
            throw ApiException::notFound('Aplikasi tidak ditemukan.', 'module_not_found');
        }

        $allowed = $actor->hasModule($moduleKey);
        $reason = null;
        if (!$allowed) {
            $reason = 'module_forbidden';
        } elseif (!ModuleRepository::isLaunchable($module)) {
            $allowed = false;
            $reason = 'module_unavailable';
        }

        return [
            'allowed' => $allowed,
            'reason' => $reason,
            'module' => $moduleKey,
            'user' => [
                'id' => $actor->id,
                'email' => $actor->email,
                'full_name' => $actor->fullName,
            ],
            'role' => ['key' => $actor->roleKey, 'name' => $actor->roleName],
            // Apps this user can open right now, so an app can offer "pindah aplikasi" without a detour.
            'apps' => $allowed ? array_values(array_map(
                static fn (array $m): array => ['key' => (string) $m['module_key'], 'name' => (string) $m['name'], 'icon' => (string) $m['icon']],
                array_filter($this->modules->all(), static fn (array $m): bool => $actor->hasModule((string) $m['module_key']) && ModuleRepository::isLaunchable($m))
            )) : [],
        ];
    }
}
