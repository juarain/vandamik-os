<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Decimal;
use VanDamik\Pos\Core\Input;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Support;

/**
 * Cashier shifts.
 *
 * Saldo kas akhir (uang tunai yang seharusnya ada di laci) =
 *     modal awal + penjualan tunai − void tunai + pemasukan tunai − pengeluaran tunai − setoran tunai
 * Only the payment method "Tunai" adds to the drawer. QRIS and every other non-cash method
 * (Transfer, Debit, …) stay in the sales reports and are shown separately, never as physical cash.
 *
 * Cash entries outside sales: cash_in = pemasukan (with an income category), expense =
 * pengeluaran (with an expense category), deposit = setoran tunai. Categories come from
 * Backoffice (CashCategories); the cashier can only pick an active one.
 *
 * A shift belongs to one outlet and one business date (the date its session started); every sale in it has the same.
 */
final class ShiftService
{
    public const ENTRY_LABELS = ['cash_in' => 'Pemasukan', 'expense' => 'Pengeluaran', 'deposit' => 'Setoran tunai'];
    /** Entry type → category kind it needs (deposit has none). */
    private const ENTRY_KIND = ['cash_in' => 'income', 'expense' => 'expense'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function current(): ?array
    {
        $this->actor->require('pos.sell');
        $s = $this->db->one('SELECT * FROM pos_shifts WHERE open_cashier_id = ? AND ' . Outlet::sql(), [$this->actor->userId]);

        return $s === null ? null : $this->detail($s);
    }

    /** May this person open the cashier now? Shown on the cashier screen before any button. @return array{allowed: bool, code: ?string, message: ?string} */
    public function opening(): array
    {
        try {
            Outlet::id();
            OpsGate::checkOpenShift($this->db, $this->actor);
        } catch (ApiException $e) {
            return ['allowed' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()];
        }

        return ['allowed' => true, 'code' => null, 'message' => null];
    }

    public function open(array $data): array
    {
        $this->actor->require('pos.sell');
        $in = new Input($data);
        $opening = $in->dec('opening_cash', 2, true, '0', false, '999999999999', 'Modal awal');
        $in->done();
        $outletId = Outlet::id();
        // Step 2 of opening the store: clocking in comes first (OpsGate).
        $date = OpsGate::checkOpenShift($this->db, $this->actor);
        try {
            $id = $this->db->transaction(function () use ($opening, $outletId, $date): int {
                $number = Support::nextNumber($this->db, 'pos_sequences', 'SHF', 'SHF');
                $id = $this->db->insert(
                    'INSERT INTO pos_shifts (outlet_id, business_date, shift_no, cashier_id, cashier_name, open_cashier_id, status, opened_at, opening_cash) VALUES (?, ?, ?, ?, ?, ?, \'open\', UTC_TIMESTAMP(), ?)',
                    [$outletId, $date, $number, $this->actor->userId, $this->actor->name, $this->actor->userId, $opening]
                );
                $this->audit->record('shift.opened', 'shift', $id, $number, ['opening_cash' => $opening, 'business_date' => $date]);

                return $id;
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                $other = $this->db->one('SELECT outlet_id, business_date FROM pos_shifts WHERE open_cashier_id = ?', [$this->actor->userId]);
                throw ApiException::conflict('Anda masih punya shift yang terbuka' . ($other !== null && !Outlet::allows($other['outlet_id']) ? ' di cabang ' . Outlet::name($other['outlet_id']) : '') . '. Tutup dulu sebelum membuka shift baru.', 'shift_already_open');
            }
            throw $e;
        }

        return $this->get($id);
    }

    /**
     * Records cash that came in or went out of the drawer during the OPEN shift (not a sale).
     * type: cash_in (pemasukan) | expense (pengeluaran) | deposit (setoran tunai).
     * cash_in/expense need an ACTIVE category of the matching kind; the note is optional.
     */
    public function addEntry(int $shiftId, array $data): array
    {
        $this->actor->require('pos.sell', 'Anda tidak memiliki izin mencatat kas shift.');
        $in = new Input($data);
        $type = $in->enum('type', array_keys(self::ENTRY_LABELS), null, 'Jenis');
        $amount = $in->dec('amount', 2, true, '0', true, '999999999999', 'Nominal');
        $note = $in->str('note', 255, false, 'Catatan');
        $categoryId = $in->int('category_id', false, 1, 65535, 'Kategori');
        $category = null;
        if ($type !== null && isset(self::ENTRY_KIND[$type])) {
            if ($categoryId === null) {
                $in->error('category_id', 'Pilih kategori ' . mb_strtolower(self::ENTRY_LABELS[$type]) . '.');
            } else {
                $category = $this->db->one('SELECT * FROM pos_cash_categories WHERE id = ?', [$categoryId]);
                if ($category === null || $category['kind'] !== self::ENTRY_KIND[$type]) {
                    $in->error('category_id', 'Kategori tidak ditemukan untuk ' . mb_strtolower(self::ENTRY_LABELS[$type]) . '.');
                    $category = null;
                } elseif (!(bool) $category['is_active']) {
                    $in->error('category_id', 'Kategori "' . $category['name'] . '" sudah dinonaktifkan Admin. Pilih kategori lain.');
                    $category = null;
                }
            }
        }
        $in->done();

        $this->db->transaction(function () use ($shiftId, $type, $amount, $note, $category): void {
            $s = $this->lockOpen($shiftId);
            if ($type !== 'cash_in') {
                $summary = $this->compute($s);
                if (Decimal::cmp($amount, $summary['expected_cash']) > 0) {
                    throw ApiException::validation(['amount' => 'Nominal melebihi uang tunai yang seharusnya ada di laci (Rp' . number_format((float) $summary['expected_cash'], 0, ',', '.') . ').']);
                }
            }
            $this->db->insert(
                'INSERT INTO pos_shift_cash_entries (outlet_id, business_date, shift_id, entry_type, category_id, category_name, amount, note, created_by, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [(int) $s['outlet_id'], (string) $s['business_date'], $shiftId, $type, $category['id'] ?? null, $category['name'] ?? null, $amount, $note, $this->actor->userId, $this->actor->name]
            );
            $this->audit->record('shift.cash_' . $type, 'shift', $shiftId, (string) $s['shift_no'], ['amount' => $amount, 'category' => $category['name'] ?? null, 'note' => $note]);
        });

        return $this->get($shiftId);
    }

    public function close(int $shiftId, array $data): array
    {
        $in = new Input($data);
        $counted = $in->dec('counted_cash', 2, true, '0', false, '999999999999', 'Uang fisik di laci');
        $note = $in->str('note', 500, false, 'Catatan');
        $in->done();

        $this->db->transaction(function () use ($shiftId, $counted, $note): void {
            $s = $this->lockOpen($shiftId);
            OpsGate::checkCloseShift($this->db, $this->actor, $s);
            $pending = (int) $this->db->scalar("SELECT COUNT(*) FROM pos_transactions WHERE shift_id = ? AND status = 'pending_payment' AND reservation_expires_at > UTC_TIMESTAMP()", [$shiftId]);
            if ($pending > 0) {
                throw ApiException::conflict("Masih ada $pending transaksi QRIS menunggu pembayaran. Konfirmasi atau batalkan dulu.", 'pending_payments');
            }
            $c = $this->compute($s);
            $diff = Decimal::sub((string) $counted, $c['expected_cash'], 2);
            $this->db->run(
                "UPDATE pos_shifts SET status = 'closed', open_cashier_id = NULL, closed_at = UTC_TIMESTAMP(),
                        cash_sales = ?, qris_sales = ?, cash_refunds = ?, cash_in = ?, expenses = ?, deposits = ?,
                        expected_cash = ?, counted_cash = ?, difference = ?, close_note = ?, closed_by = ?, closed_by_name = ?
                 WHERE id = ?",
                [$c['cash_sales'], $c['qris_sales'], $c['cash_refunds'], $c['cash_in'], $c['expenses'], $c['deposits'], $c['expected_cash'], $counted, $diff, $note, $this->actor->userId, $this->actor->name, $shiftId]
            );
            $this->audit->record('shift.closed', 'shift', $shiftId, (string) $s['shift_no'], ['expected' => $c['expected_cash'], 'counted' => $counted, 'difference' => $diff]);
        });

        return $this->get($shiftId);
    }

    public function get(int $id): array
    {
        $s = $this->db->one('SELECT * FROM pos_shifts WHERE id = ?', [$id]) ?? throw ApiException::notFound('Shift tidak ditemukan.');
        Outlet::check($s['outlet_id'], 'Shift tidak ditemukan.');
        if ((int) $s['cashier_id'] !== $this->actor->userId && !$this->actor->can('shifts.view_all')) {
            throw ApiException::notFound('Shift tidak ditemukan.');
        }

        return $this->detail($s);
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int} */
    public function list(?string $from, ?string $to, int $limit, int $offset, int $page): array
    {
        $this->actor->require('pos.sell');
        $where = [Outlet::sql()];
        $params = [];
        if (!$this->actor->can('shifts.view_all')) {
            $where[] = 'cashier_id = ?';
            $params[] = $this->actor->userId;
        }
        if ($from !== null && $to !== null) {
            $where[] = 'business_date BETWEEN ? AND ?';
            array_push($params, $from, $to);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM pos_shifts $sql", $params);
        $rows = $this->db->all("SELECT * FROM pos_shifts $sql ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);

        return ['items' => array_map(fn (array $s): array => $this->detail($s, false), $rows), 'total' => $total, 'page' => $page, 'per_page' => $limit];
    }

    /** @return array<string, mixed> */
    private function detail(array $s, bool $withEntries = true): array
    {
        $open = $s['status'] === 'open';
        $c = $open ? $this->compute($s) : [
            'cash_sales' => (string) $s['cash_sales'], 'qris_sales' => (string) $s['qris_sales'], 'cash_refunds' => (string) $s['cash_refunds'],
            'cash_in' => (string) $s['cash_in'], 'expenses' => (string) $s['expenses'], 'deposits' => (string) $s['deposits'],
            'expected_cash' => (string) $s['expected_cash'], 'transactions' => null,
        ];
        $out = [
            'id' => (int) $s['id'],
            'number' => $s['shift_no'],
            'outlet_name' => Outlet::name($s['outlet_id']),
            'business_date' => $s['business_date'],
            // Open shift: may it be closed already? (closing hour of the outlet)
            'closing' => $open ? OpsGate::closing($this->db, $this->actor, $s) : null,
            'cashier_id' => (int) $s['cashier_id'],
            'cashier_name' => $s['cashier_name'],
            'status' => $s['status'],
            'opened_at' => $s['opened_at'],
            'closed_at' => $s['closed_at'],
            'opening_cash' => Decimal::trim((string) $s['opening_cash']),
            'cash_sales' => Decimal::trim($c['cash_sales']),
            'qris_sales' => Decimal::trim($c['qris_sales']),
            'cash_refunds' => Decimal::trim($c['cash_refunds']),
            'cash_in' => Decimal::trim($c['cash_in']),
            'expenses' => Decimal::trim($c['expenses']),
            'deposits' => Decimal::trim($c['deposits']),
            'expected_cash' => Decimal::trim($c['expected_cash']),
            'other_sales' => Decimal::trim($this->otherSales((int) $s['id'])),
            'by_method' => $this->byMethod((int) $s['id']),
            'counted_cash' => $s['counted_cash'] !== null ? Decimal::trim((string) $s['counted_cash']) : null,
            'difference' => $s['difference'] !== null ? Decimal::trim((string) $s['difference']) : null,
            'close_note' => $s['close_note'],
            'closed_by_name' => $s['closed_by_name'],
            'transactions' => $c['transactions'] ?? (int) $this->db->scalar("SELECT COUNT(*) FROM pos_transactions WHERE shift_id = ? AND status IN ('paid','voided')", [(int) $s['id']]),
            'is_mine' => (int) $s['cashier_id'] === $this->actor->userId,
        ];
        if ($withEntries) {
            $entries = $this->db->all('SELECT * FROM pos_shift_cash_entries WHERE shift_id = ? ORDER BY id', [(int) $s['id']]);
            $out['entries'] = array_map(static fn (array $e): array => self::entry($e), $entries);
            // Totals per category for the closing report (old entries without a category: per type).
            $byCat = [];
            foreach ($entries as $e) {
                $key = $e['entry_type'] . ':' . ($e['category_name'] ?? '');
                $byCat[$key] ??= ['type' => $e['entry_type'], 'label' => self::ENTRY_LABELS[$e['entry_type']], 'category' => $e['category_name'], 'total' => '0', 'count' => 0];
                $byCat[$key]['total'] = Decimal::add($byCat[$key]['total'], (string) $e['amount'], 2);
                $byCat[$key]['count']++;
            }
            $order = ['cash_in' => 0, 'expense' => 1, 'deposit' => 2];
            usort($byCat, static fn (array $a, array $b): int => [$order[$a['type']], (string) $a['category']] <=> [$order[$b['type']], (string) $b['category']]);
            $out['entries_by_category'] = array_map(static fn (array $r): array => ['total' => Decimal::trim($r['total'])] + $r, $byCat);
        }

        return $out;
    }

    /** @param array<string, mixed> $e @return array<string, mixed> */
    public static function entry(array $e): array
    {
        return [
            'id' => (int) $e['id'],
            'type' => $e['entry_type'],
            'label' => self::ENTRY_LABELS[$e['entry_type']] ?? $e['entry_type'],
            'category_id' => $e['category_id'] === null ? null : (int) $e['category_id'],
            'category' => $e['category_name'],
            'amount' => Decimal::trim((string) $e['amount']),
            'note' => $e['note'],
            'by' => $e['created_by_name'],
            'at' => $e['created_at'],
        ];
    }

    /** @return array{cash_sales: string, qris_sales: string, cash_refunds: string, cash_in: string, expenses: string, deposits: string, expected_cash: string, transactions: int} */
    private function compute(array $s): array
    {
        $id = (int) $s['id'];
        $sales = $this->db->one(
            "SELECT COALESCE(SUM(CASE WHEN payment_method = 'cash' AND status IN ('paid','voided') THEN total ELSE 0 END), 0) AS cash_sales,
                    COALESCE(SUM(CASE WHEN payment_method = 'qris' AND status = 'paid' THEN total ELSE 0 END), 0) AS qris_sales,
                    COALESCE(SUM(status IN ('paid','voided')), 0) AS n
             FROM pos_transactions WHERE shift_id = ?",
            [$id]
        );
        $refunds = (string) $this->db->scalar("SELECT COALESCE(SUM(total), 0) FROM pos_transactions WHERE void_shift_id = ? AND status = 'voided' AND payment_method = 'cash'", [$id]);
        $entries = ['expense' => '0', 'deposit' => '0', 'cash_in' => '0'];
        foreach ($this->db->all('SELECT entry_type, SUM(amount) AS s FROM pos_shift_cash_entries WHERE shift_id = ? GROUP BY entry_type', [$id]) as $e) {
            $entries[$e['entry_type']] = (string) $e['s'];
        }
        $expected = Decimal::sub(
            Decimal::add(Decimal::add((string) $s['opening_cash'], $entries['cash_in'], 2), (string) $sales['cash_sales'], 2),
            Decimal::add(Decimal::add($refunds, $entries['expense'], 2), $entries['deposit'], 2),
            2
        );

        return [
            'cash_sales' => Decimal::round((string) $sales['cash_sales'], 2),
            'qris_sales' => Decimal::round((string) $sales['qris_sales'], 2),
            'cash_refunds' => Decimal::round($refunds, 2),
            'cash_in' => Decimal::round($entries['cash_in'], 2),
            'expenses' => Decimal::round($entries['expense'], 2),
            'deposits' => Decimal::round($entries['deposit'], 2),
            'expected_cash' => $expected,
            'transactions' => (int) $sales['n'],
        ];
    }

    /** Paid sales of the shift through methods other than cash and QRIS (never in the drawer). */
    private function otherSales(int $shiftId): string
    {
        return Decimal::round((string) $this->db->scalar(
            "SELECT COALESCE(SUM(total), 0) FROM pos_transactions WHERE shift_id = ? AND status = 'paid' AND payment_method NOT IN ('cash','qris')",
            [$shiftId]
        ), 2);
    }

    /** @return list<array{code: string, name: string, total: string, count: int}> paid sales of the shift per method */
    private function byMethod(int $shiftId): array
    {
        $names = PaymentMethods::names($this->db);

        return array_map(static fn (array $r): array => [
            'code' => (string) $r['payment_method'],
            'name' => $names[$r['payment_method']] ?? (string) $r['payment_method'],
            'total' => Decimal::trim((string) $r['total']),
            'count' => (int) $r['n'],
        ], $this->db->all(
            "SELECT payment_method, SUM(total) AS total, COUNT(*) AS n FROM pos_transactions WHERE shift_id = ? AND status = 'paid'
             GROUP BY payment_method ORDER BY payment_method = 'cash' DESC, payment_method = 'qris' DESC, total DESC",
            [$shiftId]
        ));
    }

    /** @return array<string, mixed> */
    private function lockOpen(int $shiftId): array
    {
        $s = $this->db->one('SELECT * FROM pos_shifts WHERE id = ? FOR UPDATE', [$shiftId]) ?? throw ApiException::notFound('Shift tidak ditemukan.');
        Outlet::check($s['outlet_id'], 'Shift tidak ditemukan.');
        if ((int) $s['cashier_id'] !== $this->actor->userId && !$this->actor->can('shifts.view_all')) {
            throw ApiException::forbidden('Shift ini milik kasir lain.', 'not_owner');
        }
        if ($s['status'] !== 'open') {
            throw ApiException::conflict('Shift sudah ditutup.', 'shift_closed');
        }

        return $s;
    }
}
