<?php

declare(strict_types=1);

namespace VanDamik\Api\Auth;

/** The signed-in user, loaded fresh from the database on every request. */
final class Actor
{
    /**
     * @param list<string>         $moduleKeys modules granted explicitly (ignored for full-access roles)
     * @param array<string, mixed> $row        the app_users row joined with its role
     */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $roleKey,
        public readonly string $roleName,
        public readonly int $roleLevel,
        public readonly bool $fullAccess,
        public readonly bool $canManageUsers,
        public readonly bool $canManageModules,
        public readonly bool $canManageRoles,
        public readonly array $moduleKeys,
        public readonly ?int $sessionId = null,
        public readonly array $row = [],
    ) {
    }

    /**
     * @param array<string, mixed> $row app_users joined with roles (see UserRepository::SELECT)
     * @param list<string>         $moduleKeys
     */
    public static function fromRow(array $row, array $moduleKeys, ?int $sessionId = null): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['email'],
            (string) $row['full_name'],
            (string) $row['role_key'],
            (string) $row['role_name'],
            (int) $row['role_level'],
            (bool) $row['full_access'],
            (bool) $row['can_manage_users'],
            (bool) $row['can_manage_modules'],
            (bool) $row['can_manage_roles'],
            $moduleKeys,
            $sessionId,
            $row,
        );
    }

    public function isOwner(): bool
    {
        return $this->roleKey === 'owner';
    }

    public function hasModule(string $moduleKey): bool
    {
        return $this->fullAccess || in_array($moduleKey, $this->moduleKeys, true);
    }

    public function label(): string
    {
        return $this->fullName . ' <' . $this->email . '>';
    }
}
