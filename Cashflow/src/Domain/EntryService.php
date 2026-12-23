<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Auth\Actor;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Env;
use VanDamik\Cashflow\Core\Input;
use VanDamik\Cashflow\Core\Outlet;
use VanDamik\Cashflow\Core\Support;

/**
 * Manual money in/out, corrections (reversal), history and detail.
 *
 * Nothing recorded is edited or deleted: a mistake is corrected by a reversal row (opposite
 * direction, same account, same date) that points to the original and carries the reason.
 */
final class EntryService
{
    private readonly Ledger $ledger;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
        $this->ledger = new Ledger($db);
    }

    // ================================================================ manual income / expense

    /** @param array<string, mixed> $data type, date, time?, amount, category_id, description?, reference?, idempotency_key, confirm_low_balance? */
    public function create(array $data): array
    {
        $this->actor->require('cashflow.record', 'Anda tidak memiliki izin mencatat transaksi.');
        $in = new Input($data);
        $type = $in->enum('type', ['income', 'expense'], null, 'Jenis transaksi');
        $key = $in->str('idempotency_key', 64, true, 'Kunci transaksi');
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci transaksi tidak valid. Muat ulang halaman.');
        }
        $sourceKey = 'manual:' . $key;
        $existing = $key !== null ? $this->db->one('SELECT id FROM cashflow_entries WHERE source_key = ?', [$sourceKey]) : null;
        if ($existing !== null) {
            return $this->get((int) $existing['id']) + ['replayed' => true];
        }
        $amount = Ledger::amount($in, 'amount');
        $date = $in->date('date', true, 'Tanggal transaksi');
        $time = Ledger::time($in, 'time');
        $categoryId = $in->int('category_id', true, 1, 65535, 'Kategori');
        $description = $in->str('description', 255, false, 'Keterangan');
        $reference = $in->str('reference', 100, false, 'Referensi');
        $confirm = $in->bool('confirm_low_balance');
        $this->checkDate($in, 'date', $date, $time);
        $in->done();
        $outletId = Outlet::id();

        $category = $this->ledger->category($categoryId, $type);
        $id = $this->write(function () use ($type, $amount, $date, $time, $category, $description, $reference, $sourceKey, $confirm, $outletId): int {
            $account = $this->ledger->main($outletId, true);
            $this->checkOpening($account, $date, 'date');
            if ($type === 'expense') {
                $this->guardBalance($account, $amount, $confirm);
            }
            $id = $this->ledger->insert([
                'outlet_id' => $outletId, 'business_date' => $date, 'entry_at' => Ledger::momentUtc($date, $time), 'flow' => $type, 'direction' => $type === 'income' ? 'in' : 'out',
                'account_id' => (int) $account['id'], 'amount' => $amount, 'category_id' => $category['id'], 'category_name' => $category['name'],
                'description' => $description, 'reference' => $reference, 'source' => 'manual',
                'source_type' => $type === 'income' ? 'manual_income' : 'manual_expense', 'source_key' => $sourceKey,
                'created_by' => $this->actor->userId, 'created_by_name' => $this->actor->name,
            ]);
            $this->audit->record($type === 'income' ? 'entry.income_created' : 'entry.expense_created', 'entry', $id, $description ?? $category['name'], [
                'amount' => $amount, 'category' => $category['name'], 'date' => $date,
            ]);

            return $id;
        }, $sourceKey);

        return $this->get($id);
    }

    // ================================================================ correction (reversal)

    /** @param array<string, mixed> $data reason */
    public function reverse(int $id, array $data): array
    {
        $this->actor->require('cashflow.reverse', 'Anda tidak memiliki izin membatalkan transaksi.');
        $in = new Input($data);
        $reason = $in->str('reason', 255, true, 'Alasan pembatalan');
        $in->done();

        $this->db->transaction(function () use ($id, $reason): void {
            $e = $this->db->one('SELECT * FROM cashflow_entries WHERE id = ? FOR UPDATE', [$id]);
            if ($e === null) {
                throw ApiException::notFound('Transaksi tidak ditemukan.');
            }
            Outlet::check($e['outlet_id'], 'Transaksi tidak ditemukan.');
            if ($e['source_type'] === 'food_waste') {
                throw ApiException::conflict('Food Waste mengikuti laporan bahan rusak. Koreksi atau batalkan laporannya di Stock Input; Cashflow menyesuaikan otomatis.', 'use_stock_report');
            }
            if (in_array($e['source_type'], ['pos_sale', 'pos_void'], true)) {
                throw ApiException::conflict('Penjualan POS dibatalkan lewat POS (Void). Cashflow mencatat pengembaliannya otomatis.', 'use_pos_void');
            }
            if ($e['source_type'] === 'reversal') {
                throw ApiException::conflict('Baris koreksi tidak dapat dibatalkan lagi. Catat transaksi baru bila perlu.', 'is_reversal');
            }
            if ($e['status'] !== 'posted') {
                throw ApiException::conflict('Transaksi ini sudah dibatalkan.', 'already_reversed');
            }
            $rows = [$e];
            if ($e['pair_entry_id'] !== null) {
                $pair = $this->db->one('SELECT * FROM cashflow_entries WHERE id = ? FOR UPDATE', [(int) $e['pair_entry_id']]);
                if ($pair !== null && $pair['status'] === 'posted') {
                    $rows[] = $pair;
                }
            }
            foreach ($rows as $r) {
                $this->ledger->insert([
                    'outlet_id' => (int) $r['outlet_id'], 'business_date' => $r['business_date'], 'is_noncash' => (int) $r['is_noncash'],
                    'entry_at' => $r['entry_at'], 'flow' => $r['flow'], 'direction' => $r['direction'] === 'in' ? 'out' : 'in',
                    'account_id' => (int) $r['account_id'], 'amount' => (int) $r['amount'],
                    'category_id' => $r['category_id'], 'category_name' => $r['category_name'],
                    'description' => 'Koreksi ' . $r['entry_no'] . ($r['description'] ? ' — ' . $r['description'] : ''),
                    'reference' => $r['reference'], 'source' => $r['source'], 'source_type' => 'reversal',
                    'source_id' => $r['source_id'], 'source_ref' => $r['source_ref'], 'source_key' => 'reversal:' . $r['id'],
                    'reverses_entry_id' => (int) $r['id'], 'reason' => $reason,
                    'created_by' => $this->actor->userId, 'created_by_name' => $this->actor->name,
                ]);
                $this->db->run("UPDATE cashflow_entries SET status = 'reversed' WHERE id = ?", [(int) $r['id']]);
            }
            $this->audit->record('entry.reversed', 'entry', $id, (string) $e['entry_no'], [
                'reason' => $reason, 'amount' => (int) $e['amount'], 'source_type' => $e['source_type'], 'rows' => count($rows),
            ]);
        });

        return $this->get($id);
    }

    // ================================================================ history

    /** @param array<string, mixed> $f */
    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        [$where, $params] = self::filters($f);
        // Rows of the former "pindah saldo" / "setoran" only moved money between accounts: net zero, not shown.
        $where[] = "e.flow <> 'transfer'";
        $where[] = Outlet::sql('e.outlet_id');
        $sql = 'WHERE ' . implode(' AND ', $where);
        $agg = $this->db->one(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN e.direction = 'in' AND e.is_noncash = 0 THEN e.amount ELSE 0 END), 0) AS total_in,
                    COALESCE(SUM(CASE WHEN e.direction = 'out' AND e.is_noncash = 0 THEN e.amount ELSE 0 END), 0) AS total_out,
                    COALESCE(SUM(CASE WHEN e.is_noncash = 0 THEN 0 WHEN e.direction = 'out' THEN CAST(e.amount AS SIGNED) ELSE -CAST(e.amount AS SIGNED) END), 0) AS total_waste
             FROM cashflow_entries e $sql",
            $params
        );
        // Balance right after each row (same order as the balance: date, then id).
        $rows = $this->db->all(
            "SELECT e.*,
                    CASE WHEN e.is_noncash = 0 AND " . Ledger::countsSql() . " THEN a.opening_balance + (
                        SELECT COALESCE(SUM(IF(x.direction = 'in', CAST(x.amount AS SIGNED), -CAST(x.amount AS SIGNED))), 0)
                        FROM cashflow_entries x
                        WHERE x.account_id = e.account_id AND x.is_noncash = 0
                          AND x.business_date >= a.opening_date
                          AND (x.entry_at < e.entry_at OR (x.entry_at = e.entry_at AND x.id <= e.id))
                    ) ELSE NULL END AS balance_after
             FROM cashflow_entries e
             JOIN cashflow_accounts a ON a.id = e.account_id
             $sql
             ORDER BY e.entry_at DESC, e.id DESC
             LIMIT $limit OFFSET $offset",
            $params
        );

        return [
            'items' => array_map([Ledger::class, 'format'], $rows),
            'total' => (int) $agg['n'],
            'total_in' => (int) $agg['total_in'],
            'total_out' => (int) $agg['total_out'],
            'total_waste' => (int) $agg['total_waste'],
            'page' => $page,
            'per_page' => $limit,
        ];
    }

    /**
     * @param array<string, mixed> $f from, to (local dates), direction, category_id, source, flow, search
     * @return array{0: list<string>, 1: list<mixed>}
     */
    public static function filters(array $f): array
    {
        $where = [];
        $params = [];
        $date = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        if ($date($f['from'] ?? null)) {
            $where[] = 'e.business_date >= ?';
            $params[] = (string) $f['from'];
        }
        if ($date($f['to'] ?? null)) {
            $where[] = 'e.business_date <= ?';
            $params[] = (string) $f['to'];
        }
        if (in_array($f['direction'] ?? null, ['in', 'out'], true)) {
            $where[] = 'e.direction = ?';
            $params[] = $f['direction'];
        }
        if (in_array($f['flow'] ?? null, ['income', 'expense'], true)) {
            $where[] = 'e.flow = ?';
            $params[] = $f['flow'];
        }
        if (in_array($f['source'] ?? null, ['manual', 'pos', 'purchase', 'stock'], true)) {
            $where[] = 'e.source = ?';
            $params[] = $f['source'];
        }
        if (isset($f['category_id']) && ctype_digit((string) $f['category_id'])) {
            $where[] = 'e.category_id = ?';
            $params[] = (int) $f['category_id'];
        }
        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = Support::like(mb_substr($search, 0, 80));
            $where[] = '(e.description LIKE ? OR e.entry_no LIKE ? OR e.source_ref LIKE ? OR e.reference LIKE ? OR e.category_name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }

        return [$where, $params];
    }

    /** One ledger row with its linked rows and the POS/Purchase document it came from. */
    public function get(int $id): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        $e = $this->db->one('SELECT * FROM cashflow_entries WHERE id = ?', [$id]);
        if ($e === null) {
            throw ApiException::notFound('Transaksi tidak ditemukan.');
        }
        Outlet::check($e['outlet_id'], 'Transaksi tidak ditemukan.');
        $out = Ledger::format($e);
        $related = static fn (?array $r): ?array => $r === null ? null : Ledger::format($r);
        $join = 'SELECT e.* FROM cashflow_entries e WHERE ';
        $out['pair'] = $e['pair_entry_id'] !== null ? $related($this->db->one($join . 'e.id = ?', [(int) $e['pair_entry_id']])) : null;
        $out['reverses'] = $e['reverses_entry_id'] !== null ? $related($this->db->one($join . 'e.id = ?', [(int) $e['reverses_entry_id']])) : null;
        $out['reversed_by'] = array_map([Ledger::class, 'format'], $this->db->all($join . 'e.reverses_entry_id = ? ORDER BY e.id', [$id]));
        $out['origin'] = $this->origin($e);
        $out['can'] = [
            'reverse' => $this->actor->can('cashflow.reverse') && $e['status'] === 'posted' && $e['source_type'] !== 'reversal'
                && !in_array($e['source_type'], ['pos_sale', 'pos_void', 'food_waste'], true),
        ];

        return $out;
    }

    /** Where an automatic row came from, so it can be traced back to POS or Purchase. */
    private function origin(array $e): ?array
    {
        $type = $e['source_type'] === 'reversal' && $e['reverses_entry_id'] !== null
            ? (string) $this->db->scalar('SELECT source_type FROM cashflow_entries WHERE id = ?', [(int) $e['reverses_entry_id']])
            : (string) $e['source_type'];
        $sourceId = $e['source_id'] !== null ? (int) $e['source_id'] : null;
        if ($sourceId === null) {
            return null;
        }
        $posUrl = rtrim(Env::get('POS_URL', '') ?? '', '/');
        $invUrl = rtrim(Env::get('INVENTORY_URL', '') ?? '', '/');
        try {
            if (in_array($type, ['pos_sale', 'pos_void'], true)) {
                $t = $this->db->one(
                    'SELECT t.id, t.txn_no, t.status, t.channel, t.total, t.payment_method, t.cashier_name, t.paid_at, t.voided_at, t.voided_by_name, t.void_reason,
                            p.amount, p.status AS payment_status, COALESCE(pm.name, p.method_code) AS method_name
                     FROM pos_payments p JOIN pos_transactions t ON t.id = p.transaction_id
                     LEFT JOIN pos_payment_methods pm ON pm.code = p.method_code WHERE p.id = ?',
                    [$sourceId]
                );
                if ($t === null) {
                    return ['module' => 'pos', 'missing' => true, 'title' => 'Transaksi POS ' . $e['source_ref'], 'note' => 'Data asal sudah tidak ada di POS (dihapus lewat Reset Data POS).'];
                }
                $status = ['paid' => 'Lunas', 'voided' => 'Dibatalkan (void)', 'pending_payment' => 'Menunggu pembayaran', 'cancelled' => 'Dibatalkan', 'expired' => 'Kedaluwarsa'];

                return [
                    'module' => 'pos', 'missing' => false, 'title' => 'Transaksi POS ' . $t['txn_no'],
                    'url' => $posUrl !== '' ? $posUrl . '/#/bo/transaksi' : null,
                    'fields' => [
                        ['Nomor transaksi', $t['txn_no']],
                        ['Status', $status[$t['status']] ?? $t['status']],
                        ['Total transaksi', 'Rp' . number_format((float) $t['total'], 0, ',', '.')],
                        ['Dibayar dengan', $t['method_name'] . ' · Rp' . number_format((float) $t['amount'], 0, ',', '.')],
                        ['Kasir', $t['cashier_name'] . ($t['channel'] === 'manual' ? ' (input manual)' : '')],
                        ['Dibayar pada', $t['paid_at'], 'datetime'],
                        ...($t['voided_at'] ? [['Di-void pada', $t['voided_at'], 'datetime'], ['Di-void oleh', (string) $t['voided_by_name']], ['Alasan void', (string) $t['void_reason']]] : []),
                    ],
                ];
            }
            if (in_array($type, ['pos_cash_in', 'pos_expense', 'pos_deposit'], true)) {
                $c = $this->db->one(
                    'SELECT c.*, s.shift_no, s.cashier_name, s.status AS shift_status, s.opened_at, s.closed_at, s.difference
                     FROM pos_shift_cash_entries c JOIN pos_shifts s ON s.id = c.shift_id WHERE c.id = ?',
                    [$sourceId]
                );
                if ($c === null) {
                    return ['module' => 'pos', 'missing' => true, 'title' => 'Kas shift ' . $e['source_ref'], 'note' => 'Data asal sudah tidak ada di POS (dihapus lewat Reset Data POS).'];
                }
                $kind = ['cash_in' => 'Pemasukan', 'expense' => 'Pengeluaran', 'deposit' => 'Setoran tunai'];

                return [
                    'module' => 'pos', 'missing' => false, 'title' => 'Shift kasir ' . $c['shift_no'],
                    'url' => $posUrl !== '' ? $posUrl . '/#/bo/shift' : null,
                    'fields' => [
                        ['Jenis', $kind[$c['entry_type']] ?? $c['entry_type']],
                        ['Nominal', 'Rp' . number_format((float) $c['amount'], 0, ',', '.')],
                        ['Kategori di POS', (string) ($c['category_name'] ?? '—')],
                        ['Catatan', (string) ($c['note'] ?? '—')],
                        ['Dicatat oleh', (string) $c['created_by_name']],
                        ['Dicatat pada', $c['created_at'], 'datetime'],
                        ['Shift', $c['shift_no'] . ' · ' . $c['cashier_name'] . ' · ' . ($c['shift_status'] === 'open' ? 'masih buka' : 'sudah ditutup')],
                    ],
                ];
            }
            if ($type === 'food_waste') {
                $r = $this->db->one('SELECT * FROM stockin_reports WHERE id = ?', [$sourceId]);
                if ($r === null) {
                    return ['module' => 'stock', 'missing' => true, 'title' => 'Laporan bahan rusak ' . $e['source_ref'], 'note' => 'Laporan asal sudah tidak ada di Stock Input.'];
                }
                $stockUrl = rtrim(Env::get('STOCK_URL', '') ?? '', '/');
                $qty = rtrim(rtrim((string) $r['qty'], '0'), '.');
                $status = ['open' => 'Belum ditangani', 'done' => 'Sudah ditangani', 'cancelled' => 'Dibatalkan'];
                $sources = ['purchase' => 'harga pembelian terakhir', 'supplier' => 'harga standar supplier', 'admin' => 'diisi Admin'];
                $cost = $r['unit_cost'] === null ? null : (float) $r['unit_cost'];

                return [
                    'module' => 'stock', 'missing' => false, 'title' => 'Laporan bahan rusak ' . $r['report_no'],
                    'url' => $stockUrl !== '' ? $stockUrl . '/#/laporan/' . $r['id'] : null,
                    'fields' => [
                        ['Nomor laporan', (string) $r['report_no']],
                        ['Bahan', (string) $r['item_name']],
                        ['Jumlah rusak', str_replace('.', ',', $qty) . ' ' . $r['unit_code']],
                        ...($cost !== null ? [['Harga per ' . $r['unit_code'], 'Rp' . rtrim(rtrim(number_format($cost, 2, ',', '.'), '0'), ',') . ' (' . ($sources[$r['cost_source']] ?? 'harga') . ')']] : []),
                        ['Dilaporkan oleh', (string) $r['created_by_name']],
                        ['Waktu laporan', $r['created_at'], 'datetime'],
                        ['Tanggal operasional', $r['business_date'], 'date'],
                        ['Keterangan', (string) ($r['note'] ?? '—')],
                        ['Status laporan', $status[$r['status']] ?? $r['status']],
                        ...($r['correct_reason'] ? [['Dikoreksi', $r['corrected_by_name'] . ' — ' . $r['correct_reason']]] : []),
                        ...($r['cancel_reason'] ? [['Dibatalkan', $r['cancelled_by_name'] . ' — ' . $r['cancel_reason']]] : []),
                    ],
                ];
            }
            if (in_array($type, ['purchase_payment', 'purchase_refund'], true)) {
                $p = (new PurchasePayments($this->db, $this->actor, $this->audit))->summary($sourceId);
                if ($p === null) {
                    return ['module' => 'purchase', 'missing' => true, 'title' => 'Pembelian ' . $e['source_ref'], 'note' => 'Data pembelian sudah tidak ada di Inventory.'];
                }

                return [
                    'module' => 'purchase', 'missing' => false, 'title' => 'Pembelian ' . $p['purchase_no'], 'purchase_id' => $p['id'],
                    'url' => $invUrl !== '' ? $invUrl . '/#/beli/' . $p['id'] : null,
                    'fields' => [
                        ['Nomor pembelian', $p['purchase_no']],
                        ['Supplier / toko', (string) ($p['supplier'] ?? '—')],
                        ['Tanggal pembelian', $p['purchase_date'], 'date'],
                        ['Status pembelian', $p['status_label']],
                        ['Total tagihan', 'Rp' . number_format($p['payable'], 0, ',', '.')],
                        ['Sudah dibayar', 'Rp' . number_format($p['paid'], 0, ',', '.')],
                        ['Sisa', 'Rp' . number_format(max(0, $p['remaining']), 0, ',', '.')],
                        ['Status pembayaran', $p['pay_status_label']],
                    ],
                ];
            }
        } catch (\PDOException) {
            return ['module' => 'unknown', 'missing' => true, 'title' => (string) $e['source_ref'], 'note' => 'Data asal tidak dapat dibaca.'];
        }

        return null;
    }

    // ================================================================ helpers

    private function checkDate(Input $in, string $key, ?string $date, ?string $time): void
    {
        if ($date === null) {
            return;
        }
        if ($date > Support::today()) {
            $in->error($key, 'Tanggal tidak boleh di masa depan.');

            return;
        }
        if ($time !== null && $date === Support::today() && Ledger::momentUtc($date, $time) > gmdate('Y-m-d H:i:s', time() + 300)) {
            $in->error('time', 'Jam tidak boleh di masa depan.');
        }
    }

    /** @param array<string, mixed> $account */
    private function checkOpening(array $account, string $date, string $field): void
    {
        if ($date < (string) $account['opening_date']) {
            throw ApiException::validation([$field => self::beforeStart((string) $account['opening_date'])]);
        }
    }

    public static function beforeStart(string $date): string
    {
        return 'Tanggal ini sebelum Cashflow mulai dihitung (' . (new \DateTimeImmutable($date))->format('d/m/Y') . '). Pilih tanggal sesudahnya, atau ubah tanggal mulai di Pengaturan.';
    }

    /**
     * More money leaving than the balance holds: never silently — the person is warned
     * first (409 insufficient_balance) and has to confirm explicitly.
     *
     * @param array<string, mixed> $account
     */
    public function guardBalance(array $account, int $amount, bool $confirmed): void
    {
        $balance = $this->ledger->balance((int) $account['id']);
        if ($balance - $amount < 0 && !$confirmed) {
            throw new ApiException(409, 'insufficient_balance', 'Saldo kas tercatat Rp' . number_format($balance, 0, ',', '.')
                . ', kurang dari Rp' . number_format($amount, 0, ',', '.') . '. Saldo akan menjadi minus. Lanjutkan?', [
                'balance' => $balance, 'amount' => $amount, 'after' => $balance - $amount,
            ]);
        }
    }

    /** Runs a write; a double tap that lost the race returns the row the first tap created. */
    private function write(callable $fn, string $sourceKey): int
    {
        try {
            return (int) $this->db->transaction($fn);
        } catch (\PDOException $e) {
            if (Db::isDuplicateKey($e)) {
                $row = $this->db->one('SELECT id FROM cashflow_entries WHERE source_key = ?', [$sourceKey]);
                if ($row !== null) {
                    return (int) $row['id'];
                }
            }
            throw $e;
        }
    }
}
