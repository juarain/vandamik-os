<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Auth\Actor;

/**
 * Every authorization rule in one place. The rules (in plain words):
 *
 * - Nobody changes their own role, status or app access.
 * - Users can only manage people below their own level. Owners may also
 *   manage other Owners, but the last active Owner is always protected.
 * - Users can only hand out roles below their own level (Owners: any role).
 * - Admins can only grant/revoke apps they can open themselves.
 * - Owners (full access) never depend on per-app switches.
 */
final class Policy
{
    /** @param array<string, mixed> $target user row joined with role */
    public static function canManageUser(Actor $actor, array $target): bool
    {
        if (!$actor->canManageUsers || (int) $target['id'] === $actor->id) {
            return false;
        }
        if ($actor->isOwner()) {
            return true;
        }

        return (int) $target['role_level'] < $actor->roleLevel;
    }

    /** @param array<string, mixed> $role roles row */
    public static function canAssignRole(Actor $actor, array $role): bool
    {
        if (!$actor->canManageUsers) {
            return false;
        }
        if ($actor->isOwner()) {
            return true;
        }

        return (int) $role['hierarchy_level'] < $actor->roleLevel;
    }

    public static function canGrantModule(Actor $actor, string $moduleKey): bool
    {
        return $actor->canManageUsers && $actor->hasModule($moduleKey);
    }

    public static function canManageModules(Actor $actor): bool
    {
        return $actor->canManageModules || $actor->isOwner();
    }

    /** Creating or deleting whole modules changes the portal itself: Owner only. */
    public static function canCreateModules(Actor $actor): bool
    {
        return $actor->isOwner();
    }

    public static function canManageRoles(Actor $actor): bool
    {
        return $actor->canManageRoles && $actor->isOwner();
    }

    public static function canViewAuditLog(Actor $actor): bool
    {
        return $actor->canManageUsers;
    }
}
