<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Auth\Actor;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Outlet;
use VanDamik\Cashflow\Core\Support;

/**
 * Numbers for the Cashflow dashboard of one period [from, to] (local dates, inclusive).
 *
 *   Uang masuk  = income IN  − income OUT  (void/refund POS and corrections reduce it)
 *   Uang keluar = expense OUT − expense IN (supplier refunds and corrections reduce it)
 *   Net         = Uang masuk − Uang keluar
 * Rows of the former transfers between accounts are never income or expense. Food Waste is shown on its own
 * line: those goods were already paid for, so counting the loss as money out again would be double.
 * One SQL aggregate per block — no per-row queries.
 */
final class Dashboard
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    public function get(string $from, string $to): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
        if ($days > 1100) {
            throw ApiException::validation(['from' => 'Rentang tanggal maksimal 3 tahun.']);
        }
        $range = [$from, $to];

        $t = ['income_in' => 0, 'income_out' => 0, 'expense_in' => 0, 'expense_out' => 0];
        foreach ($this->db->all("SELECT flow, direction, SUM(amount) AS s FROM cashflow_entries WHERE " . self::scope() . " GROUP BY flow, direction", $range) as $r) {
            $t[$r['flow'] . '_' . $r['direction']] = (int) $r['s'];
        }
        $income = $t['income_in'] - $t['income_out'];
        $expense = $t['expense_out'] - $t['expense_in'];

        return [
            'period' => ['from' => $from, 'to' => $to, 'days' => $days],
            'summary' => [
                'income' => $income,
                'income_gross' => $t['income_in'],
                'income_corrections' => $t['income_out'],
                'expense' => $expense,
                'expense_gross' => $t['expense_out'],
                'expense_corrections' => $t['expense_in'],
                'net' => $income - $expense,
                'balance' => $this->balance(),
            ],
            'chart' => $this->chart($from, $to, $days, $range),
            'by_category' => $this->byCategory($range),
            'by_source' => $this->bySource($range),
            'food_waste' => $this->foodWaste($range),
            'purchases' => $this->purchases(),
            'shifts' => $this->shiftDifferences($range),
            'recent' => array_map([Ledger::class, 'format'], $this->db->all(
                "SELECT e.* FROM cashflow_entries e
                 WHERE " . Outlet::sql('e.outlet_id') . " AND e.business_date BETWEEN ? AND ? AND e.flow <> 'transfer' ORDER BY e.entry_at DESC, e.id DESC LIMIT 6",
                $range
            )),
        ];
    }

    /** Money rows of the chosen outlet(s) between two business dates. */
    private static function scope(): string
    {
        return Outlet::sql() . " AND business_date BETWEEN ? AND ? AND flow <> 'transfer' AND is_noncash = 0";
    }

    /** Balance of the chosen outlet, or of all chosen outlets together. */
    private function balance(): int
    {
        $sum = 0;
        foreach (Outlet::ids() as $id) {
            $sum += (new Ledger($this->db))->balance(Settings::all($this->db, $id)['main_account']);
        }

        return $sum;
    }

    /** Damaged goods of this period, and the reports that still need a price. null = Stock Input is not installed. */
    private function foodWaste(array $range): ?array
    {
        $r = $this->db->one(
            "SELECT COALESCE(SUM(IF(direction = 'out', CAST(amount AS SIGNED), -CAST(amount AS SIGNED))), 0) AS total, COALESCE(SUM(source_type = 'food_waste' AND status = 'posted'), 0) AS n
             FROM cashflow_entries WHERE " . Outlet::sql() . ' AND business_date BETWEEN ? AND ? AND is_noncash = 1',
            $range
        );
        try {
            $open = $this->db->all(
                "SELECT id, report_no, outlet_id, business_date, item_name, qty, unit_code, created_by_name FROM stockin_reports
                 WHERE " . Outlet::sql() . " AND kind = 'damaged' AND rev > 0 AND status <> 'cancelled' AND waste_value IS NULL ORDER BY id DESC LIMIT 50"
            );
        } catch (\PDOException) {
            return null;
        }

        return [
            'total' => (int) $r['total'],
            'count' => (int) $r['n'],
            'needs_cost' => array_map(static fn (array $o): array => [
                'id' => (int) $o['id'], 'number' => (string) $o['report_no'], 'date' => (string) $o['business_date'], 'item' => (string) $o['item_name'],
                'qty' => rtrim(rtrim((string) $o['qty'], '0'), '.'), 'unit' => $o['unit_code'], 'by' => (string) $o['created_by_name'], 'outlet_name' => Outlet::name($o['outlet_id']),
            ], $open),
        ];
    }

    /** Daily buckets up to 31 days, weekly (Monday) up to ~4 months, monthly beyond. */
    private function chart(string $from, string $to, int $days, array $range): array
    {
        $group = $days <= 31 ? 'day' : ($days <= 120 ? 'week' : 'month');
        $byDay = [];
        foreach ($this->db->all(
            "SELECT business_date AS d, flow, direction, SUM(amount) AS s
             FROM cashflow_entries WHERE " . self::scope() . "
             GROUP BY d, flow, direction",
            $range
        ) as $r) {
            $sign = ($r['flow'] === 'income') === ($r['direction'] === 'in') ? 1 : -1;
            $byDay[(string) $r['d']][$r['flow']] = ($byDay[(string) $r['d']][$r['flow']] ?? 0) + $sign * (int) $r['s'];
        }
        $key = static function (\DateTimeImmutable $d) use ($group): string {
            return match ($group) {
                'day' => $d->format('Y-m-d'),
                'week' => $d->modify('monday this week')->format('Y-m-d'),
                default => $d->format('Y-m-01'),
            };
        };
        $buckets = [];
        $cursor = new \DateTimeImmutable($from);
        $last = new \DateTimeImmutable($to);
        while ($cursor <= $last) {
            $k = $key($cursor);
            $buckets[$k] ??= ['key' => $k, 'from' => $cursor->format('Y-m-d'), 'to' => $cursor->format('Y-m-d'), 'income' => 0, 'expense' => 0];
            $buckets[$k]['to'] = $cursor->format('Y-m-d');
            $day = $byDay[$cursor->format('Y-m-d')] ?? [];
            $buckets[$k]['income'] += $day['income'] ?? 0;
            $buckets[$k]['expense'] += $day['expense'] ?? 0;
            $cursor = $cursor->modify('+1 day');
        }
        foreach ($buckets as &$b) {
            $b['net'] = $b['income'] - $b['expense'];
        }

        return ['group' => $group, 'buckets' => array_values($buckets)];
    }

    private function byCategory(array $range): array
    {
        $out = ['income' => [], 'expense' => []];
        foreach ($this->db->all(
            "SELECT flow, COALESCE(category_name, 'Tanpa kategori') AS name,
                    SUM(IF((flow = 'income') = (direction = 'in'), CAST(amount AS SIGNED), -CAST(amount AS SIGNED))) AS total
             FROM cashflow_entries WHERE " . self::scope() . "
             GROUP BY flow, name HAVING total <> 0 ORDER BY total DESC",
            $range
        ) as $r) {
            $out[$r['flow']][] = ['name' => (string) $r['name'], 'total' => (int) $r['total']];
        }

        return $out;
    }

    private function bySource(array $range): array
    {
        $labels = ['pos' => 'POS', 'purchase' => 'Pembelian', 'manual' => 'Catatan manual'];
        $out = ['income' => [], 'expense' => []];
        foreach ($this->db->all(
            "SELECT flow, source, SUM(IF((flow = 'income') = (direction = 'in'), CAST(amount AS SIGNED), -CAST(amount AS SIGNED))) AS total
             FROM cashflow_entries WHERE " . self::scope() . "
             GROUP BY flow, source HAVING total <> 0 ORDER BY total DESC",
            $range
        ) as $r) {
            $out[$r['flow']][] = ['source' => (string) $r['source'], 'label' => $labels[$r['source']] ?? $r['source'], 'total' => (int) $r['total']];
        }

        return $out;
    }

    private function purchases(): ?array
    {
        if (!PurchasePayments::available($this->db)) {
            return null;
        }
        $list = (new PurchasePayments($this->db, $this->actor, $this->audit))->list(['status' => 'open'], 1, 0, 1);

        return $list['summary'];
    }

    /** Closed shifts with a cash difference (selisih) — information for reconciliation, never posted. */
    private function shiftDifferences(array $range): ?array
    {
        try {
            $rows = $this->db->all(
                'SELECT id, outlet_id, shift_no, cashier_name, closed_at, expected_cash, counted_cash, difference
                 FROM pos_shifts WHERE ' . Outlet::sql() . ' AND status = \'closed\' AND business_date BETWEEN ? AND ? AND difference IS NOT NULL AND difference <> 0
                 ORDER BY closed_at DESC LIMIT 20',
                $range
            );
            $closed = (int) $this->db->scalar("SELECT COUNT(*) FROM pos_shifts WHERE " . Outlet::sql() . " AND status = 'closed' AND business_date BETWEEN ? AND ?", $range);
        } catch (\PDOException) {
            return null;
        }

        return [
            'closed' => $closed,
            'items' => array_map(static fn (array $s): array => [
                'shift_no' => (string) $s['shift_no'], 'outlet_name' => Outlet::name($s['outlet_id']),
                'cashier_name' => (string) $s['cashier_name'],
                'closed_at' => (string) $s['closed_at'],
                'expected' => (int) round((float) $s['expected_cash']),
                'counted' => (int) round((float) $s['counted_cash']),
                'difference' => (int) round((float) $s['difference']),
            ], $rows),
        ];
    }

    public static function validDate(?string $d): bool
    {
        return $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    public static function today(): string
    {
        return Support::today();
    }
}
