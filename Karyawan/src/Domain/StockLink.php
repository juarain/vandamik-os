<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;

/**
 * Read-only view of the daily stock count in Van Damik Stock Input (same database, tables stockin_*).
 * Karyawan never writes them: staff count in Stock Input, this module only shows the step and checks
 * it before clocking out. When Stock Input is not installed there is simply nothing to count.
 */
final class StockLink
{
    /** Number of items that must be counted on this business date. */
    public static function due(Db $db, string $date, int $outletId): int
    {
        $weekday = (string) (new \DateTimeImmutable($date . ' 12:00:00'))->format('N');
        try {
            return (int) $db->scalar(
                "SELECT COUNT(*) FROM stockin_check_items s JOIN inventory_items i ON i.id = s.inventory_item_id
                 WHERE s.outlet_id = ? AND s.is_active = 1 AND i.status = 'active' AND LOCATE(?, s.weekdays) > 0",
                [$outletId, $weekday]
            );
        } catch (\PDOException) {
            return 0;
        }
    }

    public static function report(Db $db, string $date, int $outletId): ?array
    {
        try {
            $r = $db->one('SELECT id, count_no, status, submitted_by_name, submitted_at, reviewed_by_name, review_note FROM stockin_counts WHERE outlet_id = ? AND business_date = ?', [$outletId, $date]);
        } catch (\PDOException) {
            return null;
        }

        return $r === null ? null : [
            'id' => (int) $r['id'], 'number' => $r['count_no'], 'status' => (string) $r['status'], 'submitted_by_name' => $r['submitted_by_name'],
            'submitted_at' => $r['submitted_at'], 'reviewed_by_name' => $r['reviewed_by_name'], 'review_note' => $r['review_note'],
        ];
    }

    /** Counts waiting for the Admin. */
    public static function pending(Db $db): int
    {
        try {
            return (int) $db->scalar("SELECT COUNT(*) FROM stockin_counts WHERE status = 'submitted' AND " . Outlet::sql());
        } catch (\PDOException) {
            return 0;
        }
    }

    /** Was this person given the Stock Input app in the Portal? Without it they cannot be asked to count. */
    public static function hasAccess(Db $db, int $userId): bool
    {
        try {
            return (int) $db->scalar(
                "SELECT COUNT(*) FROM modules m JOIN user_module_permissions p ON p.module_id = m.id
                 WHERE m.module_key = 'stock_input' AND m.status = 'active' AND p.user_id = ?",
                [$userId]
            ) > 0;
        } catch (\PDOException) {
            return false;
        }
    }
}
