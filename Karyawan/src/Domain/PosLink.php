<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Outlet;

/**
 * Read-only view of POS cashier shifts (same database). Karyawan never writes pos_* tables:
 * the cashier is opened and closed in POS, which asks this module's tables for permission.
 * When POS is not installed, every answer is "no shift".
 */
final class PosLink
{
    private ?bool $available = null;

    public function __construct(private readonly Db $db)
    {
    }

    public function available(): bool
    {
        if ($this->available === null) {
            try {
                $this->db->scalar('SELECT COUNT(business_date) + COUNT(outlet_id) FROM pos_shifts WHERE 1 = 0');
                $this->available = true;
            } catch (\PDOException) {
                $this->available = false;
            }
        }

        return $this->available;
    }

    public function openShift(int $userId): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $s = $this->db->one("SELECT * FROM pos_shifts WHERE open_cashier_id = ? AND status = 'open'", [$userId]);

        return $s === null ? null : $this->shift($s);
    }

    /** Last shift of this cashier on a business date. */
    public function lastShift(int $userId, int $outletId, string $businessDate): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $s = $this->db->one('SELECT * FROM pos_shifts WHERE cashier_id = ? AND outlet_id = ? AND business_date = ? ORDER BY id DESC LIMIT 1', [$userId, $outletId, $businessDate]);

        return $s === null ? null : $this->shift($s);
    }

    /** Was the cashier of the store opened on this business date, by anyone? @return array{cashier_name: string, opened_at: string}|null */
    public function storeOpened(int $outletId, string $businessDate): ?array
    {
        return !$this->available() ? null
            : $this->db->one('SELECT cashier_name, opened_at FROM pos_shifts WHERE outlet_id = ? AND business_date = ? ORDER BY id LIMIT 1', [$outletId, $businessDate]);
    }

    /** Names of cashiers whose shift is still open in this outlet. @return list<string> */
    public function openIn(int $outletId): array
    {
        return !$this->available() ? []
            : array_map(static fn (array $r): string => (string) $r['cashier_name'], $this->db->all("SELECT cashier_name FROM pos_shifts WHERE outlet_id = ? AND status = 'open' ORDER BY id", [$outletId]));
    }

    /** Shifts of the chosen outlet(s) on a business date, plus the ones still open. @return list<array<string, mixed>> */
    public function shiftsOn(string $businessDate): array
    {
        if (!$this->available()) {
            return [];
        }

        return array_map(fn (array $s): array => $this->shift($s), $this->db->all(
            "SELECT * FROM pos_shifts WHERE (business_date = ? OR (status = 'open' AND business_date < ?)) AND " . Outlet::sql() . ' ORDER BY id DESC LIMIT 200',
            [$businessDate, $businessDate]
        ));
    }

    private function shift(array $s): array
    {
        $sales = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS total FROM pos_transactions WHERE shift_id = ? AND status = 'paid'",
            [(int) $s['id']]
        ) ?? ['n' => 0, 'total' => 0];

        return [
            'id' => (int) $s['id'],
            'number' => (string) $s['shift_no'],
            'outlet_name' => Outlet::name($s['outlet_id']),
            'business_date' => (string) $s['business_date'],
            'cashier_id' => (int) $s['cashier_id'],
            'cashier_name' => (string) $s['cashier_name'],
            'status' => (string) $s['status'],
            'opened_at' => (string) $s['opened_at'],
            'closed_at' => $s['closed_at'],
            'opening_cash' => (string) $s['opening_cash'],
            'expected_cash' => $s['expected_cash'] !== null ? (string) $s['expected_cash'] : null,
            'counted_cash' => $s['counted_cash'] !== null ? (string) $s['counted_cash'] : null,
            'difference' => $s['difference'] !== null ? (string) $s['difference'] : null,
            'sales_count' => (int) $sales['n'],
            'sales_total' => (string) $sales['total'],
        ];
    }
}
