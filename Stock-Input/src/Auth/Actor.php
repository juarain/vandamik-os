<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Auth;

use VanDamik\StockInput\Core\ApiException;

/**
 * The signed-in user as confirmed by the Portal API for this request.
 * Identity, role and module access always come from the Portal — never from the browser.
 */
final class Actor
{
    /** @param list<string> $capabilities */
    public function __construct(
        public readonly int $userId,
        public readonly string $name,
        public readonly string $email,
        public readonly string $roleKey,
        public readonly string $roleName,
        public readonly array $capabilities,
        /** @var list<array<string, string>> other apps this user may open (key, name, icon) */
        public readonly array $apps = [],
    ) {
    }

    public function can(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function require(string $capability, string $message = 'Anda tidak memiliki izin untuk tindakan ini.'): void
    {
        if (!$this->can($capability)) {
            throw ApiException::forbidden($message, 'permission_denied');
        }
    }

    public function isOwner(): bool
    {
        return $this->roleKey === 'owner';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->userId,
            'name' => $this->name,
            'email' => $this->email,
            'role' => ['key' => $this->roleKey, 'name' => $this->roleName, 'label' => Capabilities::roleLabel($this->roleKey)],
            'capabilities' => $this->capabilities,
            'apps' => $this->apps,
        ];
    }
}
