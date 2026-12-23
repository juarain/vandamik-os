<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Outlet;

/**
 * Brings money movements of the POS into the cash ledger — automatically, without anyone typing
 * them again, and without changing a single POS table (read-only access to pos_*).
 *
 *   pos_payments confirmed/refunded    → income IN   (pos_sale), any payment method
 *   transaction voided (refunded)      → income OUT, linked to the sale (pos_void)
 *   shift cash entry "cash_in"         → income IN   (pos_cash_in)
 *   shift cash entry "expense"         → expense OUT (pos_expense)
 *   shift cash entry "deposit"         → not recorded: the money only moves from the drawer to the
 *                                        bank, the one balance of the business does not change
 *
 *   stockin_reports (damaged goods)    → Food Waste (food_waste), a loss without money leaving: is_noncash = 1.
 *                                        Corrected or cancelled report → the old row is reversed, the new value booked
 *
 * Pending, cancelled and expired POS transactions are never money. Each source row has a unique
 * source_key in the ledger, so running the sync again — on every page load, twice at the same
 * time, after a timeout — can never record anything twice. Only movements on/after the
 * Cashflow start date are taken. Shift differences (selisih) are NOT posted: they are shown as
 * reconciliation information only.
 */
final class Sync
{
    private const BATCH = 300;
    private const AUTO_NAME = 'Otomatis (POS)';
    private const STOCK_NAME = 'Otomatis (Stock Input)';

    private readonly Ledger $ledger;

    public function __construct(private readonly Db $db)
    {
        $this->ledger = new Ledger($db);
    }

    /**
     * Every outlet is brought up to date, whichever one the user looks at.
     *
     * @return array{ran: bool, pos_sales: int, pos_voids: int, pos_cash: int, food_waste: int, pos_available: bool}
     */
    public function run(): array
    {
        $result = ['ran' => false, 'pos_sales' => 0, 'pos_voids' => 0, 'pos_cash' => 0, 'food_waste' => 0, 'pos_available' => $this->posInstalled()];
        $stock = $this->stockInstalled();
        if (!$result['pos_available'] && !$stock) {
            return $result;
        }
        // One sync at a time; a second simultaneous request waits briefly, then just reads.
        if ((int) $this->db->scalar("SELECT GET_LOCK('vdos_cashflow_sync', 5)") !== 1) {
            return $result;
        }
        try {
            $result['ran'] = true;
            foreach (Outlet::every() as $o) {
                $outletId = (int) $o['id'];
                $settings = Settings::all($this->db, $outletId) + ['outlet_id' => $outletId];
                if ($result['pos_available']) {
                    $result['pos_sales'] += $this->sales($settings);
                    $result['pos_voids'] += $this->voids($settings);
                    $result['pos_cash'] += $this->cashEntries($settings);
                }
                if ($stock) {
                    $result['food_waste'] += $this->foodWaste($settings);
                }
            }
        } finally {
            $this->db->scalar("SELECT RELEASE_LOCK('vdos_cashflow_sync')");
        }

        return $result;
    }

    private function stockInstalled(): bool
    {
        try {
            $this->db->scalar('SELECT rev FROM stockin_reports LIMIT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /** Damaged goods. One report = one valid row; the key carries the revision of the report. */
    private function foodWaste(array $settings): int
    {
        $count = 0;
        $cat = $this->ledger->systemCategory('food_waste', 'expense', 'Food Waste');
        $rows = $this->db->all(
            "SELECT r.*, e.id AS entry_id, e.entry_no, e.entry_at AS old_at, e.business_date AS old_date, e.amount AS old_amount, e.account_id AS old_account, e.category_id AS old_category,
                    e.category_name AS old_category_name, e.description AS old_description
             FROM stockin_reports r
             LEFT JOIN cashflow_entries e ON e.source_type = 'food_waste' AND e.source_id = r.id AND e.status = 'posted'
             WHERE r.outlet_id = ? AND r.kind = 'damaged' AND r.rev > 0
               AND ((e.id IS NULL AND r.status <> 'cancelled' AND r.waste_value > 0 AND r.business_date >= ?)
                 OR (e.id IS NOT NULL AND (r.status = 'cancelled' OR e.source_key <> CONCAT('food_waste:', r.id, ':', r.rev))))
             ORDER BY r.id LIMIT " . self::BATCH,
            [$settings['outlet_id'], $settings['start_date']]
        );
        foreach ($rows as $r) {
            $post = [];
            if ($r['entry_id'] !== null) {
                $cancelled = $r['status'] === 'cancelled';
                $post[] = [
                    'outlet_id' => $settings['outlet_id'], 'business_date' => $r['old_date'], 'is_noncash' => 1, 'entry_at' => $r['old_at'], 'flow' => 'expense', 'direction' => 'in',
                    'account_id' => (int) $r['old_account'], 'amount' => (int) $r['old_amount'], 'category_id' => $r['old_category'], 'category_name' => $r['old_category_name'],
                    'description' => 'Koreksi ' . $r['entry_no'] . ' — ' . $r['old_description'], 'source' => 'stock', 'source_type' => 'reversal', 'source_id' => (int) $r['id'],
                    'source_ref' => $r['report_no'], 'source_key' => 'reversal:' . $r['entry_id'], 'reverses_entry_id' => (int) $r['entry_id'],
                    'reason' => $cancelled ? 'Laporan dibatalkan: ' . $r['cancel_reason'] : ($r['correct_reason'] !== null ? 'Laporan dikoreksi: ' . $r['correct_reason'] : 'Harga bahan diperbarui'),
                    'created_by_name' => self::STOCK_NAME . ' · ' . ($cancelled ? $r['cancelled_by_name'] : ($r['corrected_by_name'] ?? $r['cost_by_name'])),
                ];
            }
            if ($r['status'] !== 'cancelled' && $r['waste_value'] !== null && (string) $r['business_date'] >= $settings['start_date']) {
                $qty = str_replace('.', ',', rtrim(rtrim((string) $r['qty'], '0'), '.'));
                $post[] = [
                    'outlet_id' => $settings['outlet_id'], 'business_date' => $r['business_date'], 'is_noncash' => 1, 'entry_at' => $r['created_at'], 'flow' => 'expense', 'direction' => 'out',
                    'account_id' => $settings['main_account'], 'amount' => (int) $r['waste_value'], 'category_id' => $cat['id'], 'category_name' => $cat['name'],
                    'description' => 'Bahan rusak: ' . $r['item_name'] . ' ' . $qty . ' ' . $r['unit_code'] . ($r['note'] !== null && $r['note'] !== '' ? ' · ' . $r['note'] : ''),
                    'source' => 'stock', 'source_type' => 'food_waste', 'source_id' => (int) $r['id'], 'source_ref' => $r['report_no'],
                    'source_key' => 'food_waste:' . $r['id'] . ':' . $r['rev'], 'created_by_name' => self::STOCK_NAME . ' · dilaporkan ' . $r['created_by_name'],
                ];
            }
            $count += $post !== [] && $this->post($post, $r['entry_id'] !== null ? (int) $r['entry_id'] : null) ? 1 : 0;
        }

        return $count;
    }

    private function posInstalled(): bool
    {
        try {
            $this->db->scalar('SELECT 1 FROM pos_payments LIMIT 1');
            $this->db->scalar('SELECT 1 FROM pos_shift_cash_entries LIMIT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    private function sales(array $settings): int
    {
        $count = 0;
        $cat = $this->ledger->systemCategory('pos_sales', 'income', 'Penjualan POS');
        do {
            $rows = $this->db->all(
                "SELECT p.id, p.method_code, CAST(ROUND(p.amount) AS SIGNED) AS amount, t.id AS txn_id, t.txn_no, t.paid_at, t.business_date, t.channel,
                        COALESCE(pm.name, p.method_code) AS method_name
                 FROM pos_transactions t
                 JOIN pos_payments p ON p.transaction_id = t.id
                 LEFT JOIN pos_payment_methods pm ON pm.code = p.method_code
                 WHERE t.outlet_id = ? AND t.business_date >= ? AND t.status IN ('paid','voided') AND p.status IN ('confirmed','refunded') AND p.amount >= 0.5
                   AND NOT EXISTS (SELECT 1 FROM cashflow_entries e WHERE e.source_type = 'pos_sale' AND e.source_id = p.id)
                 ORDER BY t.paid_at, p.id
                 LIMIT " . self::BATCH,
                [$settings['outlet_id'], $settings['start_date']]
            );
            foreach ($rows as $r) {
                $ok = $this->post([[
                    'outlet_id' => $settings['outlet_id'], 'business_date' => $r['business_date'], 'entry_at' => $r['paid_at'], 'flow' => 'income', 'direction' => 'in', 'account_id' => $settings['main_account'], 'amount' => (int) $r['amount'],
                    'category_id' => $cat['id'], 'category_name' => $cat['name'],
                    'description' => 'Penjualan ' . $r['txn_no'] . ' · ' . $r['method_name'] . ($r['channel'] === 'manual' ? ' (input manual POS)' : ''),
                    'source' => 'pos', 'source_type' => 'pos_sale', 'source_id' => (int) $r['id'], 'source_ref' => $r['txn_no'],
                    'source_key' => 'pos_payment:' . $r['id'], 'created_by_name' => self::AUTO_NAME,
                ]]);
                $count += $ok ? 1 : 0;
            }
        } while (count($rows) === self::BATCH);

        return $count;
    }

    private function voids(array $settings): int
    {
        $count = 0;
        $cat = $this->ledger->systemCategory('pos_sales', 'income', 'Penjualan POS');
        do {
            $rows = $this->db->all(
                "SELECT p.id, p.method_code, CAST(ROUND(p.amount) AS SIGNED) AS amount, t.txn_no, t.voided_at, t.voided_by_name, t.void_reason,
                        COALESCE(pm.name, p.method_code) AS method_name, s.id AS sale_entry_id
                 FROM pos_transactions t
                 JOIN pos_payments p ON p.transaction_id = t.id
                 LEFT JOIN pos_payment_methods pm ON pm.code = p.method_code
                 LEFT JOIN cashflow_entries s ON s.source_type = 'pos_sale' AND s.source_id = p.id
                 WHERE t.outlet_id = ? AND t.status = 'voided' AND t.voided_at >= ? AND p.status = 'refunded' AND p.amount >= 0.5
                   AND NOT EXISTS (SELECT 1 FROM cashflow_entries e WHERE e.source_type = 'pos_void' AND e.source_id = p.id)
                 ORDER BY t.voided_at, p.id
                 LIMIT " . self::BATCH,
                [$settings['outlet_id'], Outlet::range($settings['start_date'], $settings['start_date'], $settings['outlet_id'])[0]]
            );
            foreach ($rows as $r) {
                $saleId = $r['sale_entry_id'] !== null ? (int) $r['sale_entry_id'] : null;
                $ok = $this->post([[
                    'outlet_id' => $settings['outlet_id'], 'entry_at' => $r['voided_at'], 'flow' => 'income', 'direction' => 'out', 'account_id' => $settings['main_account'], 'amount' => (int) $r['amount'],
                    'category_id' => $cat['id'], 'category_name' => $cat['name'],
                    'description' => 'Void ' . $r['txn_no'] . ' · uang dikembalikan' . ($r['void_reason'] ? ' — ' . $r['void_reason'] : ''),
                    'source' => 'pos', 'source_type' => 'pos_void', 'source_id' => (int) $r['id'], 'source_ref' => $r['txn_no'],
                    'source_key' => 'pos_void:' . $r['id'], 'reverses_entry_id' => $saleId,
                    'reason' => $r['void_reason'], 'created_by_name' => self::AUTO_NAME . ($r['voided_by_name'] ? ' · void oleh ' . $r['voided_by_name'] : ''),
                ]], $saleId);
                $count += $ok ? 1 : 0;
            }
        } while (count($rows) === self::BATCH);

        return $count;
    }

    private function cashEntries(array $settings): int
    {
        $count = 0;
        do {
            $rows = $this->db->all(
                "SELECT c.id, c.entry_type, c.category_name, CAST(ROUND(c.amount) AS SIGNED) AS amount, c.note, c.created_by_name, c.created_at, c.business_date,
                        s.shift_no
                 FROM pos_shift_cash_entries c
                 JOIN pos_shifts s ON s.id = c.shift_id
                 WHERE c.outlet_id = ? AND c.business_date >= ? AND c.amount >= 0.5 AND c.entry_type <> 'deposit'
                   AND NOT EXISTS (SELECT 1 FROM cashflow_entries e WHERE e.source_type IN ('pos_cash_in','pos_expense') AND e.source_id = c.id)
                 ORDER BY c.created_at, c.id
                 LIMIT " . self::BATCH,
                [$settings['outlet_id'], $settings['start_date']]
            );
            foreach ($rows as $r) {
                $who = ' · ' . $r['created_by_name'];
                $base = [
                    'outlet_id' => $settings['outlet_id'], 'business_date' => $r['business_date'], 'entry_at' => $r['created_at'], 'amount' => (int) $r['amount'], 'source' => 'pos', 'source_id' => (int) $r['id'],
                    'source_ref' => $r['shift_no'], 'created_by_name' => self::AUTO_NAME,
                ];
                $note = $r['note'] !== null && $r['note'] !== '' ? ' · ' . $r['note'] : '';
                $income = $r['entry_type'] === 'cash_in';
                $cat = $this->ledger->categoryByName($income ? 'income' : 'expense', (string) ($r['category_name'] ?? ''));
                $ok = $this->post([$base + [
                    'flow' => $income ? 'income' : 'expense', 'direction' => $income ? 'in' : 'out', 'account_id' => $settings['main_account'],
                    'category_id' => $cat['id'], 'category_name' => $cat['name'],
                    'description' => ($income ? 'Kas masuk shift' : 'Kas keluar shift') . $who . $note,
                    'source_type' => $income ? 'pos_cash_in' : 'pos_expense', 'source_key' => 'pos_cash:' . $r['id'],
                ]]);
                $count += $ok ? 1 : 0;
            }
        } while (count($rows) === self::BATCH);

        return $count;
    }

    /**
     * Writes one source movement atomically.
     * A duplicate source_key means another request recorded it a moment earlier: not an error.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function post(array $rows, ?int $reverses = null): bool
    {
        try {
            $this->db->transaction(function () use ($rows, $reverses): void {
                foreach ($rows as $row) {
                    $this->ledger->insert($row);
                }
                if ($reverses !== null) {
                    $this->db->run("UPDATE cashflow_entries SET status = 'reversed' WHERE id = ?", [$reverses]);
                }
            });

            return true;
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }
    }
}
