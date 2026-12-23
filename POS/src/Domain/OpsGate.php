<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Support;

/**
 * Connects the cashier shift to the fixed order of opening and closing the store (Van Damik Karyawan, tables hr_*):
 *
 *   BUKA  absen masuk → BUKA KASIR → laporan buka toko
 *   TUTUP TUTUP KASIR → laporan tutup toko → absen pulang
 *
 * Opening needs an open attendance; closing is refused before the outlet's closing hour. Owner and Admin have no
 * attendance and may always act (their action is in the audit log). An Admin can lift the closing hour for one
 * employee and day with the override "closing_early". Read-only: POS never writes hr_* tables.
 */
final class OpsGate
{
    private static function manages(Actor $actor): bool
    {
        return in_array($actor->roleKey, ['owner', 'admin'], true);
    }

    /** @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null} [employee, open attendance]; nulls when not an employee */
    private static function work(Db $db, int $userId): array
    {
        try {
            $e = $db->one("SELECT * FROM hr_employees WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL", [$userId]);

            return [$e, $e === null ? null : $db->one("SELECT * FROM hr_attendance WHERE employee_id = ? AND status = 'open' ORDER BY work_date DESC, id DESC LIMIT 1", [(int) $e['id']])];
        } catch (\PDOException) {
            return [null, null]; // Karyawan module not installed
        }
    }

    /** Checks whether this person may open the cashier now. @return string the business date of the new shift */
    public static function checkOpenShift(Db $db, Actor $actor): string
    {
        [$e, $att] = self::manages($actor) ? [null, null] : self::work($db, $actor->userId);
        if ($e !== null && (bool) $e['attendance_required'] && $att === null) {
            throw ApiException::conflict('Absen masuk dulu di aplikasi Karyawan sebelum membuka kasir.', 'attendance_required');
        }
        if ($att !== null && (int) $att['outlet_id'] !== Outlet::id()) {
            throw ApiException::conflict('Anda sedang bertugas di cabang ' . Outlet::name($att['outlet_id']) . '. Buka kasir di cabang itu.', 'other_outlet');
        }

        // The whole session keeps the date on which it started, also after midnight.
        return (string) ($att['work_date'] ?? Support::today());
    }

    /**
     * May this person close this shift now?
     *
     * @param array<string, mixed> $shift
     * @return array{allowed: bool, opens_clock: ?string, message: ?string}
     */
    public static function closing(Db $db, Actor $actor, array $shift): array
    {
        $open = ['allowed' => true, 'opens_clock' => null, 'message' => null];
        if (self::manages($actor)) {
            return $open;
        }
        $outletId = (int) $shift['outlet_id'];
        $date = (string) $shift['business_date'];
        [$e, $att] = self::work($db, $actor->userId);
        $opens = Outlet::closingOpensAt($outletId, $date, $att === null || (bool) $att['closing_duty'], $att['sched_end'] ?? null);
        if ($opens === null || Support::nowUtc() >= $opens) {
            return $open;
        }
        if ($e !== null && (int) $db->scalar("SELECT COUNT(*) FROM hr_overrides WHERE employee_id = ? AND work_date = ? AND override_type IN ('closing_early', 'clock_out')", [(int) $e['id'], $date]) > 0) {
            return $open;
        }
        $clock = Outlet::clock($opens, $outletId);

        return ['allowed' => false, 'opens_clock' => $clock, 'message' => 'Belum waktunya tutup kasir. Tutup toko baru bisa dimulai pukul ' . $clock . '.'];
    }

    /** @param array<string, mixed> $shift */
    public static function checkCloseShift(Db $db, Actor $actor, array $shift): void
    {
        $c = self::closing($db, $actor, $shift);
        if (!$c['allowed']) {
            throw ApiException::conflict((string) $c['message'], 'closing_not_open');
        }
    }
}
