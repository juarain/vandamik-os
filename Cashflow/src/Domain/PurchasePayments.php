<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Auth\Actor;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Input;
use VanDamik\Cashflow\Core\Outlet;
use VanDamik\Cashflow\Core\Support;

/**
 * Payments of purchases recorded in Inventory & Purchase (inventory_purchases, read-only here).
 *
 * A purchase is NOT money: only a payment is. The purchase module has no payment fields, so
 * payments live in the cash ledger (source = purchase, source_id = purchase id):
 *   paid      = Σ OUT − Σ IN of the purchase's ledger rows (payments, refunds, corrections)
 *   payable   = purchase total rounded to whole rupiah
 *   remaining = payable − paid
 * Every payment is its own ledger row (partial payments add up, nothing is overwritten), and the
 * purchase row is locked while paying so two people cannot pay the same remainder twice.
 */
final class PurchasePayments
{
    /** Purchases that can be paid: everything that is a real purchase (not a draft, not rejected/cancelled). */
    public const PAYABLE = ['submitted', 'returned', 'approved', 'partially_received', 'received'];
    public const STATUS_LABELS = [
        'draft' => 'Draft', 'submitted' => 'Menunggu dicek', 'returned' => 'Perlu revisi', 'approved' => 'Disetujui',
        'partially_received' => 'Diterima sebagian', 'received' => 'Selesai diterima', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan',
    ];
    public const PAY_LABELS = ['unpaid' => 'Belum dibayar', 'partial' => 'Dibayar sebagian', 'paid' => 'Lunas', 'over' => 'Lebih bayar', 'refund_due' => 'Perlu pengembalian dana', 'none' => 'Tidak ada tagihan'];

    private const PAID_SQL = "(SELECT source_id, SUM(IF(direction = 'out', CAST(amount AS SIGNED), -CAST(amount AS SIGNED))) AS paid, MAX(entry_at) AS last_at
                               FROM cashflow_entries WHERE source = 'purchase' GROUP BY source_id)";

    private readonly Ledger $ledger;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
        $this->ledger = new Ledger($db);
    }

    public static function available(Db $db): bool
    {
        try {
            $db->scalar('SELECT 1 FROM inventory_purchases LIMIT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /** @param array<string, mixed> $f status (open|unpaid|partial|paid|attention|all), search */
    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        if (!self::available($this->db)) {
            return ['available' => false, 'items' => [], 'total' => 0, 'page' => $page, 'per_page' => $limit, 'summary' => null];
        }
        $scope = $this->scope();
        $payable = "'" . implode("','", self::PAYABLE) . "'";
        $paid = 'COALESCE(x.paid, 0)';
        $due = 'CAST(ROUND(p.total) AS SIGNED)';
        $where = ["p.status <> 'draft'", $scope];
        $params = [];
        $status = (string) ($f['status'] ?? 'open');
        $where[] = match ($status) {
            'unpaid' => "p.status IN ($payable) AND $paid <= 0 AND $due > 0",
            'partial' => "p.status IN ($payable) AND $paid > 0 AND $paid < $due",
            'paid' => "p.status IN ($payable) AND $paid = $due AND $due > 0",
            'attention' => "(($paid > 0 AND p.status NOT IN ($payable)) OR $paid > $due)",
            'all' => '1 = 1',
            default => "p.status IN ($payable) AND $paid < $due",
        };
        $search = trim((string) ($f['search'] ?? ''));
        if ($search !== '') {
            $like = Support::like(mb_substr($search, 0, 80));
            $where[] = '(p.purchase_no LIKE ? OR p.invoice_no LIKE ? OR p.supplier_name LIKE ? OR p.store_name LIKE ? OR s.name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $from = 'FROM inventory_purchases p LEFT JOIN inventory_suppliers s ON s.id = p.supplier_id LEFT JOIN ' . self::PAID_SQL . ' x ON x.source_id = p.id';
        $sql = 'WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar("SELECT COUNT(*) $from $sql", $params);
        $rows = $this->db->all(
            "SELECT p.id, p.outlet_id, p.purchase_no, p.purchase_date, p.status, p.total, p.invoice_no, p.created_by_name,
                    COALESCE(s.name, p.supplier_name, p.store_name) AS supplier, $paid AS paid, x.last_at
             $from $sql ORDER BY p.purchase_date DESC, p.id DESC LIMIT $limit OFFSET $offset",
            $params
        );
        // Totals of what is still open (independent of the filter shown).
        $sum = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM($due - $paid), 0) AS remaining
             FROM inventory_purchases p LEFT JOIN " . self::PAID_SQL . " x ON x.source_id = p.id
             WHERE p.status IN ($payable) AND $paid < $due AND $scope"
        );
        $attention = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM inventory_purchases p JOIN " . self::PAID_SQL . " x ON x.source_id = p.id
             WHERE " . Outlet::sql('p.outlet_id') . " AND (($paid > 0 AND p.status NOT IN ($payable)) OR $paid > $due)"
        );

        return [
            'available' => true,
            'start_date' => Settings::all($this->db, (int) Outlet::current()['id'])['start_date'],
            'items' => array_map(fn (array $r): array => $this->shape($r), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $limit,
            'summary' => ['open_count' => (int) $sum['n'], 'open_remaining' => (int) $sum['remaining'], 'attention' => $attention],
        ];
    }

    /** Purchases of the chosen outlet(s) since Cashflow started there, or already paid. */
    private function scope(): string
    {
        $parts = array_map(fn (int $id): string => '(p.outlet_id = ' . $id . ' AND (p.purchase_date >= ' . $this->db->pdo()->quote(Settings::all($this->db, $id)['start_date']) . ' OR x.paid IS NOT NULL))', Outlet::ids());

        return '(' . implode(' OR ', $parts) . ')';
    }

    /** Detail with every payment / refund / correction row. */
    public function get(int $id): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        $p = $this->summary($id);
        if ($p === null) {
            throw ApiException::notFound('Pembelian tidak ditemukan.');
        }
        Outlet::check($p['outlet_id'], 'Pembelian tidak ditemukan.');
        $p['lines'] = array_map(static fn (array $l): array => [
            'name' => (string) $l['item_name'], 'qty' => rtrim(rtrim((string) $l['qty'], '0'), '.'), 'unit' => (string) $l['unit_label'], 'subtotal' => (int) round((float) $l['subtotal']),
        ], $this->db->all('SELECT item_name, qty, unit_label, subtotal FROM inventory_purchase_items WHERE purchase_id = ? ORDER BY line_no', [$id]));
        $p['entries'] = array_map([Ledger::class, 'format'], $this->db->all(
            "SELECT e.* FROM cashflow_entries e WHERE e.source = 'purchase' AND e.source_id = ? ORDER BY e.entry_at, e.id",
            [$id]
        ));
        $p['can'] = [
            'pay' => $this->actor->can('cashflow.record') && in_array($p['status'], self::PAYABLE, true) && $p['remaining'] > 0,
            'refund' => $this->actor->can('cashflow.record') && $p['paid'] > 0,
        ];

        return $p;
    }

    /** @return array<string, mixed>|null */
    public function summary(int $id): ?array
    {
        $r = $this->db->one(
            'SELECT p.id, p.outlet_id, p.purchase_no, p.purchase_date, p.status, p.total, p.invoice_no, p.created_by_name, p.notes,
                    COALESCE(s.name, p.supplier_name, p.store_name) AS supplier, COALESCE(x.paid, 0) AS paid, x.last_at
             FROM inventory_purchases p LEFT JOIN inventory_suppliers s ON s.id = p.supplier_id
             LEFT JOIN ' . self::PAID_SQL . ' x ON x.source_id = p.id WHERE p.id = ?',
            [$id]
        );

        return $r === null ? null : $this->shape($r);
    }

    /** @param array<string, mixed> $data amount, date, time?, note?, idempotency_key, confirm_low_balance? */
    public function pay(int $id, array $data): array
    {
        return $this->move($id, $data, 'payment');
    }

    /** Money the supplier gave back (return, cancelled order, overpayment). */
    public function refund(int $id, array $data): array
    {
        return $this->move($id, $data, 'refund');
    }

    /** @param array<string, mixed> $data */
    private function move(int $id, array $data, string $kind): array
    {
        $this->actor->require('cashflow.record', 'Anda tidak memiliki izin mencatat pembayaran.');
        if (!self::available($this->db)) {
            throw ApiException::conflict('Modul Purchase tidak tersedia di database ini.', 'purchase_unavailable');
        }
        $in = new Input($data);
        $key = $in->str('idempotency_key', 64, true, 'Kunci transaksi');
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci transaksi tidak valid. Muat ulang halaman.');
        }
        $sourceKey = 'purchase_' . $kind . ':' . $key;
        if ($key !== null && $this->db->one('SELECT id FROM cashflow_entries WHERE source_key = ?', [$sourceKey]) !== null) {
            return $this->get($id) + ['replayed' => true];
        }
        $amount = Ledger::amount($in, 'amount', $kind === 'payment' ? 'Nominal pembayaran' : 'Nominal pengembalian');
        $date = $in->date('date', true, 'Tanggal');
        $time = Ledger::time($in, 'time');
        $note = $in->str('note', 255, false, 'Catatan');
        $confirm = $in->bool('confirm_low_balance');
        if ($date !== null && $date > Support::today()) {
            $in->error('date', 'Tanggal tidak boleh di masa depan.');
        }
        $in->done();

        try {
            $this->db->transaction(function () use ($id, $kind, $amount, $date, $time, $note, $confirm, $sourceKey): void {
                // Lock the purchase: payments of the same purchase are checked one after the other.
                $locked = $this->db->one('SELECT id FROM inventory_purchases WHERE id = ? FOR UPDATE', [$id]);
                if ($locked === null) {
                    throw ApiException::notFound('Pembelian tidak ditemukan.');
                }
                $p = $this->summary($id);
                $outletId = Outlet::check($p['outlet_id'], 'Pembelian tidak ditemukan.');
                if ($kind === 'payment') {
                    if (!in_array($p['status'], self::PAYABLE, true)) {
                        throw ApiException::conflict('Pembelian berstatus "' . $p['status_label'] . '" tidak dapat dibayar.', 'not_payable');
                    }
                    if ($p['remaining'] <= 0) {
                        throw ApiException::conflict('Pembelian ini sudah lunas.', 'already_paid');
                    }
                    if ($amount > $p['remaining']) {
                        throw ApiException::validation(['amount' => 'Melebihi sisa tagihan Rp' . number_format($p['remaining'], 0, ',', '.') . '.']);
                    }
                } elseif ($amount > $p['paid']) {
                    throw ApiException::validation(['amount' => 'Melebihi jumlah yang sudah dibayar Rp' . number_format($p['paid'], 0, ',', '.') . '.']);
                }
                $account = $this->ledger->main($outletId, true);
                if ($date < (string) $account['opening_date']) {
                    throw ApiException::validation(['date' => EntryService::beforeStart((string) $account['opening_date'])]);
                }
                if ($kind === 'payment') {
                    (new EntryService($this->db, $this->actor, $this->audit))->guardBalance($account, $amount, $confirm);
                }
                $cat = $this->ledger->systemCategory('purchase', 'expense', 'Pembelian bahan baku');
                $who = $p['supplier'] ? ' · ' . $p['supplier'] : '';
                $entryId = $this->ledger->insert([
                    'outlet_id' => $outletId, 'business_date' => $date, 'entry_at' => Ledger::momentUtc($date, $time), 'flow' => 'expense', 'direction' => $kind === 'payment' ? 'out' : 'in',
                    'account_id' => (int) $account['id'], 'amount' => $amount, 'category_id' => $cat['id'], 'category_name' => $cat['name'],
                    'description' => ($kind === 'payment' ? 'Bayar pembelian ' : 'Pengembalian dana pembelian ') . $p['purchase_no'] . $who . ($note ? ' — ' . $note : ''),
                    'reference' => $p['invoice_no'] ? mb_substr('Nota ' . $p['invoice_no'], 0, 100) : null,
                    'source' => 'purchase', 'source_type' => $kind === 'payment' ? 'purchase_payment' : 'purchase_refund',
                    'source_id' => $id, 'source_ref' => $p['purchase_no'], 'source_key' => $sourceKey,
                    'created_by' => $this->actor->userId, 'created_by_name' => $this->actor->name,
                ]);
                $after = $p['paid'] + ($kind === 'payment' ? $amount : -$amount);
                $this->audit->record($kind === 'payment' ? 'purchase.paid' : 'purchase.refunded', 'purchase', $id, (string) $p['purchase_no'], [
                    'amount' => $amount, 'paid_before' => $p['paid'], 'paid_after' => $after, 'payable' => $p['payable'], 'entry_id' => $entryId,
                ]);
            });
        } catch (\PDOException $e) {
            if (!Db::isDuplicateKey($e)) {
                throw $e;
            }
        }

        return $this->get($id);
    }

    private function shape(array $r): array
    {
        $payable = (int) round((float) $r['total']);
        $paid = (int) $r['paid'];
        $active = in_array($r['status'], self::PAYABLE, true);
        $pay = match (true) {
            !$active && $paid > 0 => 'refund_due',
            !$active => 'none',
            $paid > $payable => 'over',
            $payable > 0 && $paid >= $payable => 'paid',
            $payable === 0 => 'none',
            $paid > 0 => 'partial',
            default => 'unpaid',
        };

        return [
            'id' => (int) $r['id'],
            'outlet_id' => (int) $r['outlet_id'],
            'outlet_name' => Outlet::name($r['outlet_id']),
            'purchase_no' => (string) $r['purchase_no'],
            'purchase_date' => (string) $r['purchase_date'],
            'status' => (string) $r['status'],
            'status_label' => self::STATUS_LABELS[$r['status']] ?? (string) $r['status'],
            'supplier' => $r['supplier'],
            'invoice_no' => $r['invoice_no'],
            'created_by_name' => $r['created_by_name'],
            'payable' => $payable,
            'paid' => $paid,
            'remaining' => $active ? $payable - $paid : -$paid,
            'pay_status' => $pay,
            'pay_status_label' => self::PAY_LABELS[$pay],
            'last_paid_at' => $r['last_at'],
        ];
    }
}
