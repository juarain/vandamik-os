<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Db;

/** The only place where the status of a contract changes: checks the step, saves it and writes the history. */
final class Flow
{
    public const LABELS = [
        'draft' => 'Draft', 'waiting_data' => 'Menunggu Pengisian', 'data_complete' => 'Data Lengkap', 'waiting_signature' => 'Menunggu Tanda Tangan',
        'completed' => 'Selesai', 'expired' => 'Kedaluwarsa', 'cancelled' => 'Dibatalkan',
    ];

    private const NEXT = [
        'draft' => ['waiting_data', 'cancelled'],
        'waiting_data' => ['data_complete', 'draft', 'expired', 'cancelled'],
        'data_complete' => ['waiting_signature', 'waiting_data', 'draft', 'expired', 'cancelled'],
        'waiting_signature' => ['completed', 'waiting_data', 'draft', 'expired', 'cancelled'],
        'expired' => ['waiting_data', 'data_complete', 'waiting_signature', 'draft', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /** Loads and locks a contract inside a transaction. */
    public static function lock(Db $db, int $id): array
    {
        return $db->one('SELECT * FROM ct_contracts WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Kontrak tidak ditemukan.', 'contract_not_found');
    }

    /** @param array<string, mixed> $set other columns to save in the same step */
    public static function move(Db $db, Audit $audit, array &$c, string $to, string $action, array $set = [], array $context = []): void
    {
        $from = (string) $c['status'];
        if (!in_array($to, self::NEXT[$from] ?? [], true)) {
            throw ApiException::conflict(match ($from) {
                'completed' => 'Kontrak ini sudah selesai dan tidak bisa diubah. Buat revisi untuk perubahan.',
                'cancelled' => 'Kontrak ini sudah dibatalkan.',
                default => 'Langkah ini belum bisa dilakukan. Status kontrak sekarang: ' . self::LABELS[$from] . '.',
            }, 'status_' . $from);
        }
        $set['status'] = $to;
        $db->run('UPDATE ct_contracts SET ' . implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($set))) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', [...array_values($set), $c['id']]);
        $audit->contract($action, array_merge($c, $set, ['status' => $from]), $context, $to);
        $c = array_merge($c, $set);
    }
}
