<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\Db;

/**
 * Read-only link to attendance in Van Damik Karyawan (same database, tables hr_*).
 * Staff who must clock in do so before counting stock; someone who is not registered as an
 * employee, and the Owner/Admin, are never stopped here.
 */
final class AttendanceLink
{
    /** @return array{blocked: bool, work_date: ?string} */
    public static function forUser(Db $db, Actor $actor, array $settings): array
    {
        $free = ['blocked' => false, 'work_date' => null];
        if ($actor->can('stock.review')) {
            return $free;
        }
        try {
            $e = $db->one("SELECT id, attendance_required FROM hr_employees WHERE user_id = ? AND status = 'active'", [$actor->userId]);
            if ($e === null) {
                return $free;
            }
            $open = $db->scalar("SELECT work_date FROM hr_attendance WHERE employee_id = ? AND status = 'open' ORDER BY work_date DESC LIMIT 1", [(int) $e['id']]);
        } catch (\PDOException) {
            return $free; // Karyawan is not installed.
        }
        if ($open !== null && $open !== false) {
            return ['blocked' => false, 'work_date' => (string) $open];
        }

        return ['blocked' => (bool) ($settings['count_requires_attendance'] ?? true) && (bool) $e['attendance_required'], 'work_date' => null];
    }
}
