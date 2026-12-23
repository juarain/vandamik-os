<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Database\Db;

/** Outlets (cabang) and which users may work in them. Owners may always use every outlet. */
final class OutletRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->all('SELECT o.*, g.name AS organization_name FROM outlets o JOIN organizations g ON g.id = o.organization_id ORDER BY o.sort_order, o.id');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT o.*, g.name AS organization_name FROM outlets o JOIN organizations g ON g.id = o.organization_id WHERE o.id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    /** The business itself ("Warung Van Damik"); every outlet belongs to it. */
    public function organization(): string
    {
        return (string) ($this->db->scalar('SELECT name FROM organizations ORDER BY id LIMIT 1') ?? 'Warung Van Damik');
    }

    /**
     * Only the name of the outlet: "Warung Van Damik - Buduk" → "Buduk". The name of the business is kept once,
     * in organizations, so it is taken off when somebody types it in front of the outlet name out of habit.
     */
    public static function branchName(string $name, string $organization): string
    {
        $words = implode('\s+', array_map(static fn (string $w): string => preg_quote($w, '/'), preg_split('/\s+/u', trim($organization)) ?: []));

        return trim((string) preg_replace('/^(?:' . $words . '|(?:(?:warung|wrg|wr)\.?\s*)?van\s+damik)(?![\p{L}\p{N}])[\s\-–—:,|\/]*/iu', '', trim($name)));
    }

    /** @return list<int> outlets this person may use (the rows, not the Owner rule) */
    public function idsForUser(int $userId): array
    {
        return array_map(static fn (array $r): int => (int) $r['outlet_id'], $this->db->all('SELECT outlet_id FROM user_outlets WHERE user_id = ? ORDER BY outlet_id', [$userId]));
    }

    /** @return list<int> outlets the signed-in manager may manage and hand out */
    public function idsForActor(Actor $actor): array
    {
        return $actor->fullAccess ? array_map(static fn (array $o): int => (int) $o['id'], $this->all()) : $this->idsForUser($actor->id);
    }

    /** @param list<int> $outletIds */
    public function replace(int $userId, array $outletIds, int $actorId): void
    {
        $this->db->run('DELETE FROM user_outlets WHERE user_id = ?', [$userId]);
        foreach ($outletIds as $id) {
            $this->db->run('INSERT INTO user_outlets (user_id, outlet_id, granted_by) VALUES (?, ?, ?)', [$userId, $id, $actorId]);
        }
    }

    /** @param array<string, mixed> $o */
    public static function present(array $o): array
    {
        $hm = static fn (mixed $t): ?string => $t !== null ? substr((string) $t, 0, 5) : null;

        return [
            'id' => (int) $o['id'],
            'name' => (string) $o['name'],
            'organization' => (string) $o['organization_name'],
            'full_name' => $o['organization_name'] . ' · ' . $o['name'],
            'phone' => $o['phone'],
            'location' => $o['location_text'],
            'location_kind' => $o['location_kind'],
            'maps_url' => Location::url($o['location_text'], $o['location_kind']),
            'timezone' => (string) $o['timezone'],
            'open_time' => $hm($o['open_time']),
            'close_time' => $hm($o['close_time']),
            'closing_start_time' => $hm($o['closing_start_time']),
            'day_cutoff' => $hm($o['day_cutoff']),
            'status' => (string) $o['status'],
        ];
    }
}
