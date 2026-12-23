<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Core;

use VanDamik\Kontrak\Auth\Actor;

/** Writes the history (ct_audit_logs). Never pass NIK, keys, or document contents in $context. */
final class Audit
{
    private function __construct(
        private readonly Db $db,
        private readonly string $type,
        private readonly ?int $actorId,
        private readonly ?string $actorName,
        private readonly string $ip,
        private readonly string $userAgent,
    ) {
    }

    public static function user(Db $db, Actor $a, string $ip, string $userAgent): self
    {
        return new self($db, 'user', $a->userId, $a->name, $ip, $userAgent);
    }

    public static function candidate(Db $db, string $name, string $ip, string $userAgent): self
    {
        return new self($db, 'candidate', null, $name, $ip, $userAgent);
    }

    public static function system(Db $db): self
    {
        return new self($db, 'system', null, 'Sistem', '', '');
    }

    /** @param array<string, mixed> $context */
    public function record(string $action, ?string $targetType = null, ?int $targetId = null, ?string $label = null, array $context = [], ?int $outletId = null, ?string $from = null, ?string $to = null): void
    {
        $this->db->run(
            'INSERT INTO ct_audit_logs (action, actor_type, actor_id, actor_name, outlet_id, target_type, target_id, target_label, from_status, to_status, context, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $action, $this->type, $this->actorId, $this->actorName, $outletId, $targetType, $targetId,
                $label === null ? null : mb_substr($label, 0, 191), $from, $to,
                $context === [] ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $this->ip !== '' ? mb_substr($this->ip, 0, 45) : null,
                $this->userAgent !== '' ? mb_substr($this->userAgent, 0, 255) : null,
            ]
        );
    }

    /** @param array<string, mixed> $contract row of ct_contracts */
    public function contract(string $action, array $contract, array $context = [], ?string $to = null): void
    {
        $this->record($action, 'contract', (int) $contract['id'], ($contract['number'] ?? null) !== null ? $contract['number'] . ' · ' . $contract['candidate_name'] : (string) $contract['candidate_name'],
            $context, (int) $contract['outlet_id'], $to !== null ? (string) $contract['status'] : null, $to);
    }
}
