<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Input;
use VanDamik\Cashflow\Core\Outlet;
use VanDamik\Cashflow\Core\Support;

/**
 * The cash ledger (cashflow_entries): the single source of truth for the balance.
 *
 * Every outlet has ONE balance (cash, bank and e-wallet together), kept on its own account row.
 * Balance = opening_balance + Σ(in) − Σ(out) of its rows whose business date is ON OR AFTER the
 * account's opening date. Rows before that date are history the opening balance already contains.
 * Nothing stores a balance that is changed directly.
 *
 * is_noncash = 1 marks a loss without money leaving the till (Food Waste). The goods were already paid for
 * when they were bought, so such a row is shown on its own line and never counts in the balance, the
 * expense total or the charts.
 */
final class Ledger
{
    /** Signed amount of ledger row "e" (BIGINT UNSIGNED must be cast before negating). */
    public const SIGNED = "IF(e.is_noncash = 1, 0, IF(e.direction = 'in', CAST(e.amount AS SIGNED), -CAST(e.amount AS SIGNED)))";
    /** Largest amount accepted from a person: Rp 999.999.999.999. */
    public const MAX_AMOUNT = 999_999_999_999;

    public const SOURCE_LABELS = [
        'manual_income' => 'Uang masuk manual',
        'manual_expense' => 'Uang keluar manual',
        'transfer' => 'Pindah saldo (lama)',
        'pos_sale' => 'Penjualan POS',
        'pos_void' => 'Void / refund POS',
        'pos_cash_in' => 'Kas masuk shift POS',
        'pos_expense' => 'Kas keluar shift POS',
        'pos_deposit' => 'Setoran tunai POS',
        'purchase_payment' => 'Pembayaran pembelian',
        'purchase_refund' => 'Pengembalian dana pembelian',
        'food_waste' => 'Food Waste (bahan rusak)',
        'reversal' => 'Koreksi (pembatalan)',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $categoryCache = [];

    public function __construct(private readonly Db $db)
    {
    }

    /** SQL: row "e" counts toward the balance of account "a" (on/after its opening date). */
    public static function countsSql(): string
    {
        return 'e.business_date >= a.opening_date';
    }

    /**
     * Moment of a person-entered transaction: the chosen business date + optional HH:MM (local; a time
     * before the outlet's cutoff is the night after that date). Without a time: now for today, 12:00 otherwise.
     */
    public static function momentUtc(string $date, ?string $time): string
    {
        if ($time === null && $date === Support::today()) {
            return Support::nowUtc();
        }

        return Outlet::moment($date, $time ?? '12:00');
    }

    /** Validated whole-rupiah amount from user input (accepts 15000, "15000", "15.000"). */
    public static function amount(Input $in, string $key, string $label = 'Nominal'): ?int
    {
        $raw = $in->raw($key);
        if ($raw === null || $raw === '') {
            $in->error($key, $label . ' wajib diisi.');

            return null;
        }
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^\d{1,3}(\.\d{3})+$|^\d{1,13}$/', trim($raw)) === 1) {
            $value = (int) str_replace('.', '', trim($raw));
        } elseif (is_float($raw) && floor($raw) === $raw) {
            $value = (int) $raw;
        } else {
            $in->error($key, $label . ' harus berupa angka rupiah utuh.');

            return null;
        }
        if ($value <= 0) {
            $in->error($key, $label . ' harus lebih dari nol.');

            return null;
        }
        if ($value > self::MAX_AMOUNT) {
            $in->error($key, $label . ' terlalu besar.');

            return null;
        }

        return $value;
    }

    /** Optional "HH:MM". */
    public static function time(Input $in, string $key): ?string
    {
        $t = $in->str($key, 5, false, 'Jam');
        if ($t !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) !== 1) {
            $in->error($key, 'Jam tidak valid (contoh 14:30).');

            return null;
        }

        return $t;
    }

    /** @param array<string, mixed> $e */
    public function insert(array $e): int
    {
        $no = Support::nextNumber($this->db, 'cashflow_sequences', 'CF', 'CF');

        return $this->db->insert(
            'INSERT INTO cashflow_entries
               (outlet_id, business_date, is_noncash, entry_no, entry_at, flow, direction, account_id, amount, category_id, category_name, description, reference,
                source, source_type, source_id, source_ref, source_key, pair_entry_id, reverses_entry_id, reason, created_by, created_by_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $e['outlet_id'], $e['business_date'] ?? Outlet::businessDate((string) $e['entry_at'], (int) $e['outlet_id']), (int) ($e['is_noncash'] ?? 0),
                $no, $e['entry_at'], $e['flow'], $e['direction'], $e['account_id'], $e['amount'],
                $e['category_id'] ?? null, isset($e['category_name']) ? mb_substr((string) $e['category_name'], 0, 60) : null,
                isset($e['description']) ? mb_substr((string) $e['description'], 0, 255) : null,
                $e['reference'] ?? null, $e['source'], $e['source_type'], $e['source_id'] ?? null,
                isset($e['source_ref']) ? mb_substr((string) $e['source_ref'], 0, 64) : null, $e['source_key'],
                $e['pair_entry_id'] ?? null, $e['reverses_entry_id'] ?? null,
                isset($e['reason']) ? mb_substr((string) $e['reason'], 0, 255) : null,
                $e['created_by'] ?? null, $e['created_by_name'] ?? null,
            ]
        );
    }

    /** @return array<int, int> balance per account row (only needed while merging the former accounts) */
    public function balances(): array
    {
        $rows = $this->db->all(
            'SELECT a.id, a.opening_balance + COALESCE(SUM(CASE WHEN ' . self::countsSql() . ' THEN ' . self::SIGNED . ' ELSE 0 END), 0) AS balance
             FROM cashflow_accounts a LEFT JOIN cashflow_entries e ON e.account_id = a.id
             GROUP BY a.id, a.opening_balance, a.opening_date'
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = (int) $r['balance'];
        }

        return $out;
    }

    public function balance(int $accountId): int
    {
        return (int) $this->db->scalar(
            'SELECT a.opening_balance + COALESCE(SUM(CASE WHEN ' . self::countsSql() . ' THEN ' . self::SIGNED . ' ELSE 0 END), 0)
             FROM cashflow_accounts a LEFT JOIN cashflow_entries e ON e.account_id = a.id WHERE a.id = ?
             GROUP BY a.id, a.opening_balance, a.opening_date',
            [$accountId]
        );
    }

    /**
     * The balance row of one outlet. With $lock, it is locked (FOR UPDATE) so two simultaneous
     * withdrawals are checked one after the other.
     *
     * @return array<string, mixed>
     */
    public function main(int $outletId, bool $lock = false): array
    {
        $id = Settings::all($this->db, $outletId)['main_account'];

        return $this->db->one('SELECT * FROM cashflow_accounts WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw ApiException::unavailable('Saldo kas belum siap. Muat ulang halaman.', 'balance_missing');
    }

    /** @return array<string, mixed> an active category of the given kind */
    public function category(int $id, string $kind): array
    {
        $c = $this->db->one('SELECT * FROM cashflow_categories WHERE id = ?', [$id]);
        if ($c === null || $c['kind'] !== $kind) {
            throw ApiException::validation(['category_id' => 'Kategori tidak ditemukan.']);
        }
        if (!(bool) $c['is_active']) {
            throw ApiException::validation(['category_id' => 'Kategori "' . $c['name'] . '" sedang nonaktif.']);
        }

        return $c;
    }

    /** The category automatic recording uses (Penjualan POS, Pembelian bahan baku); recreated if missing. */
    public function systemCategory(string $key, string $kind, string $name): array
    {
        $cacheKey = 'sys:' . $key;
        if (isset($this->categoryCache[$cacheKey])) {
            return $this->categoryCache[$cacheKey];
        }
        $c = $this->db->one('SELECT * FROM cashflow_categories WHERE system_key = ?', [$key]);
        if ($c === null) {
            $existing = $this->db->one('SELECT * FROM cashflow_categories WHERE kind = ? AND name = ?', [$kind, $name]);
            if ($existing !== null && $existing['system_key'] === null) {
                $this->db->run('UPDATE cashflow_categories SET system_key = ? WHERE id = ?', [$key, $existing['id']]);
            } else {
                $this->db->run('INSERT IGNORE INTO cashflow_categories (kind, name, system_key, sort_order) VALUES (?, ?, ?, 5)', [$kind, $existing === null ? $name : $name . ' (otomatis)', $key]);
            }
            $c = $this->db->one('SELECT * FROM cashflow_categories WHERE system_key = ?', [$key]);
        }

        return $this->categoryCache[$cacheKey] = $c;
    }

    /**
     * Category with this name (case-insensitive) for POS shift cash entries, so a POS cash
     * category always lands in the Cashflow category of the same name. Created when missing.
     */
    public function categoryByName(string $kind, string $name): array
    {
        $name = trim($name) === '' ? ($kind === 'income' ? 'Pemasukan lainnya' : 'Pengeluaran lainnya') : mb_substr(trim($name), 0, 60);
        $cacheKey = $kind . ':' . mb_strtolower($name);
        if (isset($this->categoryCache[$cacheKey])) {
            return $this->categoryCache[$cacheKey];
        }
        $c = $this->db->one('SELECT * FROM cashflow_categories WHERE kind = ? AND name = ?', [$kind, $name]);
        if ($c === null) {
            $this->db->run('INSERT IGNORE INTO cashflow_categories (kind, name, sort_order) VALUES (?, ?, 80)', [$kind, $name]);
            $c = $this->db->one('SELECT * FROM cashflow_categories WHERE kind = ? AND name = ?', [$kind, $name]);
        }

        return $this->categoryCache[$cacheKey] = $c;
    }

    /** API shape of a ledger row (optional balance_after). */
    public static function format(array $e): array
    {
        $amount = (int) $e['amount'];
        $in = $e['direction'] === 'in';

        return [
            'id' => (int) $e['id'],
            'entry_no' => (string) $e['entry_no'],
            'outlet_id' => (int) $e['outlet_id'],
            'outlet_name' => Outlet::name($e['outlet_id']),
            'business_date' => (string) $e['business_date'],
            'noncash' => (bool) $e['is_noncash'],
            'entry_at' => (string) $e['entry_at'],
            'flow' => (string) $e['flow'],
            'direction' => (string) $e['direction'],
            'amount' => $amount,
            'amount_in' => $in ? $amount : 0,
            'amount_out' => $in ? 0 : $amount,
            'category' => $e['category_id'] !== null || $e['category_name'] !== null ? ['id' => $e['category_id'] !== null ? (int) $e['category_id'] : null, 'name' => (string) $e['category_name']] : null,
            'description' => $e['description'],
            'reference' => $e['reference'],
            'source' => (string) $e['source'],
            'source_type' => (string) $e['source_type'],
            'source_label' => self::SOURCE_LABELS[$e['source_type']] ?? (string) $e['source_type'],
            'source_id' => $e['source_id'] !== null ? (int) $e['source_id'] : null,
            'source_ref' => $e['source_ref'],
            'auto' => $e['source'] !== 'manual' && $e['created_by'] === null,
            'status' => (string) $e['status'],
            'pair_entry_id' => $e['pair_entry_id'] !== null ? (int) $e['pair_entry_id'] : null,
            'reverses_entry_id' => $e['reverses_entry_id'] !== null ? (int) $e['reverses_entry_id'] : null,
            'reason' => $e['reason'],
            'created_by_name' => $e['created_by_name'],
            'created_at' => (string) $e['created_at'],
            'balance_after' => array_key_exists('balance_after', $e) && $e['balance_after'] !== null ? (int) $e['balance_after'] : null,
        ];
    }
}
