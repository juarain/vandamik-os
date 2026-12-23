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
use VanDamik\Pos\Stock\StockLedger;

/**
 * Sales.
 *
 *  CASH  → validated, stock checked and deducted (sale_out) and saved — one DB transaction.
 *  OTHER → methods the Owner added (Transfer Bank, Debit, …): the cashier confirms the money
 *          arrived before tapping "Bayar", so it is final at once, exactly like cash (no change).
 *  QRIS  → saved as "pending_payment" with a time-limited stock RESERVATION (no deduction);
 *          the cashier checks the merchant app and confirms → stock deducted, status "paid".
 *          Cancel/expiry releases the reservation. Stock is never deducted twice: one
 *          ledger row per item per transaction (unique ref_key) and a locked status check.
 *  VOID  → paid transaction becomes "voided"; reversing ledger rows put the stock back.
 *          Nothing is ever deleted.
 *
 * Every sale belongs to one outlet and one business date: those of the cashier's shift, or the chosen outlet and
 * date for a manual input. created_at / paid_at keep the real time.
 */
final class TransactionService
{
    public const STATUS_LABELS = [
        'pending_payment' => 'Menunggu pembayaran',
        'paid' => 'Lunas',
        'cancelled' => 'Dibatalkan',
        'expired' => 'Kedaluwarsa',
        'voided' => 'Dibatalkan (void)',
    ];

    public const ORDER_TYPES = [
        'dine_in' => 'Dine In',
        'take_away' => 'Take Away',
        'online' => 'Online Order',
    ];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** Releases QRIS reservations whose time is up. Cheap, idempotent, safe to call often. */
    public function expireStale(): void
    {
        // Best-effort housekeeping: availability never depends on it (every stock check ignores
        // reservations past expires_at), so a lock conflict here is simply skipped.
        try {
            $this->db->run("UPDATE pos_stock_reservations SET status = 'released', released_at = UTC_TIMESTAMP() WHERE status = 'active' AND expires_at <= UTC_TIMESTAMP()");
            $this->db->run("UPDATE pos_transactions SET status = 'expired' WHERE status = 'pending_payment' AND reservation_expires_at <= UTC_TIMESTAMP()");
        } catch (\PDOException $e) {
            if (!in_array($e->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw $e;
            }
        }
    }

    // ================================================================ create

    /** @return array<string, mixed> */
    public function create(array $data): array
    {
        $in = new Input($data);
        $key = $in->str('idempotency_key', 64, true);
        $channel = $in->enum('channel', ['pos', 'manual'], 'pos');
        $orderType = $in->enum('order_type', array_keys(self::ORDER_TYPES), 'dine_in', 'Jenis pesanan');
        $customer = $in->str('customer_name', 120, false, 'Nama pelanggan');
        $phone = $in->str('customer_phone', 30, false, 'Nomor HP');
        $note = $in->str('note', 500, false, 'Catatan pesanan');
        $items = $in->list('items', true, OrderBuilder::MAX_LINES, 'Keranjang');
        $discount = is_array($data['discount'] ?? null) ? $data['discount'] : [];
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $pin = new Input($payment);
        $method = $pin->str('method', 16, true, 'Metode pembayaran');
        $tendered = $pin->dec('amount_tendered', 2, false, '0', false, '999999999999', 'Uang diterima');
        $paidNow = $pin->bool('paid');
        if ($key !== null && !Support::isUuidish($key)) {
            $in->error('idempotency_key', 'Kunci transaksi tidak valid.');
        }
        // Manual input: the business date the sale really happened (default today), optional time.
        $when = $channel === 'manual' ? $this->manualMoment($in) : null;
        $in->done();
        $pin->done();

        $this->actor->require($channel === 'manual' ? 'transactions.manual' : 'pos.sell', $channel === 'manual' ? 'Anda tidak memiliki izin input transaksi manual.' : 'Anda tidak memiliki izin menggunakan kasir.');
        // The date/time as SENT (not "now"), so a retried request with the same key is recognised as the same.
        $hash = hash('sha256', (string) json_encode([$channel, $items, $discount, $method, $tendered, $paidNow, $customer, $phone, $note, $orderType, $when['sent'] ?? null]));

        $existing = $this->db->one('SELECT id, payload_hash FROM pos_transactions WHERE idempotency_key = ?', [$key]);
        if ($existing !== null) {
            if ($existing['payload_hash'] !== $hash) {
                throw ApiException::conflict('Transaksi ini sudah tersimpan dengan isi berbeda. Muat ulang kasir.', 'idempotency_mismatch');
            }

            return $this->get((int) $existing['id']) + ['replayed' => true];
        }

        $methodRow = $this->db->one('SELECT * FROM pos_payment_methods WHERE code = ?', [$method]);
        if ($methodRow === null || !(bool) $methodRow['is_active'] || ($method === 'qris' && !PaymentGateways::ready($this->db, 'qris'))) {
            throw ApiException::validation(['payment' => 'Metode pembayaran ini belum diaktifkan.']);
        }
        $kind = PaymentMethods::kind((string) $method);
        $settings = Settings::all($this->db);
        // Only cashier-screen sales belong to the cashier's open shift (cash drawer). A manual
        // input from Backoffice — often for an earlier date — never changes a shift's cash.
        $outletId = Outlet::id();
        $shift = $channel === 'pos' ? $this->db->one('SELECT * FROM pos_shifts WHERE open_cashier_id = ? AND outlet_id = ?', [$this->actor->userId, $outletId]) : null;
        if ($channel === 'pos' && ($settings['require_shift'] ?? true) && $shift === null) {
            throw ApiException::conflict('Buka shift kasir terlebih dahulu.', 'shift_required');
        }

        $order = (new OrderBuilder($this->db, new Catalog($this->db)))->build(
            $items,
            in_array($discount['type'] ?? 'none', ['amount', 'percent'], true) ? (string) $discount['type'] : 'none',
            isset($discount['value']) ? (string) $discount['value'] : null,
            // Cashier screen: only while the Owner allows it in Pengaturan ("Kasir boleh memberi diskon").
            $this->actor->can('discount.apply') && ($channel === 'manual' || ($settings['cashier_can_discount'] ?? false) === true)
        );

        // A manual QRIS sale of an EARLIER day was obviously paid already: no waiting bill.
        $immediate = $kind !== 'qris' || ($channel === 'manual' && ($paidNow || ($when['past_day'] ?? false)));
        $change = null;
        if ($kind === 'cash') {
            $tendered ??= $channel === 'manual' ? $order['total'] : null;
            if ($tendered === null || Decimal::cmp($tendered, $order['total']) < 0) {
                throw ApiException::validation(['payment' => 'Uang diterima kurang dari total ' . number_format((float) $order['total'], 0, ',', '.') . '.']);
            }
            $change = Decimal::sub($tendered, $order['total'], 2);
        } else {
            $tendered = null;
        }
        $date = (string) ($shift['business_date'] ?? $when['date'] ?? Support::today());
        $expiryMinutes = (int) ($settings['qris_expiry_minutes'] ?? 15);

        $this->expireStale();
        try {
            $id = $this->db->transaction(function () use ($key, $hash, $channel, $orderType, $customer, $phone, $note, $order, $method, $tendered, $change, $immediate, $shift, $expiryMinutes, $when, $outletId, $date): int {
                $ledger = new StockLedger($this->db);
                $ledger->lock(array_keys($order['requirements']));
                $ledger->assertAvailable($order['requirements']);

                $number = Support::nextNumber($this->db, 'pos_sequences', 'TRX', 'TRX');
                $expires = $immediate ? null : gmdate('Y-m-d H:i:s', time() + $expiryMinutes * 60);
                // created_at / paid_at = when the sale happened: now at the cashier, the chosen
                // date for a manual input (reports and recaps use these); entered_at = real input time.
                $at = $when['utc'] ?? gmdate('Y-m-d H:i:s');
                $id = $this->db->insert(
                    'INSERT INTO pos_transactions
                       (outlet_id, business_date, txn_no, idempotency_key, payload_hash, channel, order_type, status, shift_id, cashier_id, cashier_name, customer_name, customer_phone, order_note,
                        subtotal, discount_type, discount_value, discount_amount, total, payment_method, amount_tendered, change_amount,
                        reservation_expires_at, created_at, paid_at, entered_at, confirmed_by, confirmed_by_name)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($when !== null ? 'UTC_TIMESTAMP()' : 'NULL') . ', ?, ?)',
                    [
                        $outletId, $date, $number, $key, $hash, $channel, $orderType, $immediate ? 'paid' : 'pending_payment', $shift['id'] ?? null,
                        $this->actor->userId, $this->actor->name, $customer, $phone, $note,
                        $order['subtotal'], $order['discount_type'], $order['discount_value'], $order['discount_amount'], $order['total'],
                        $method, $tendered, $change, $expires, $at, $immediate ? $at : null,
                        $immediate ? $this->actor->userId : null, $immediate ? $this->actor->name : null,
                    ]
                );

                foreach ($order['lines'] as $n => $line) {
                    $itemId = $this->db->insert(
                        'INSERT INTO pos_transaction_items
                           (transaction_id, line_no, product_id, variant_id, product_name, variant_name, category_id, category_name,
                            qty, unit_price, addons_per_unit, line_total, note, bom_snapshot)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $id, $n + 1, $line['product_id'], $line['variant_id'], $line['product_name'], $line['variant_name'],
                            $line['category_id'], $line['category_name'], $line['qty'], $line['unit_price'], $line['addons_per_unit'],
                            $line['line_total'], $line['note'], json_encode($line['bom_snapshot'], JSON_UNESCAPED_UNICODE),
                        ]
                    );
                    foreach ($line['addons'] as $a) {
                        $this->db->run(
                            'INSERT INTO pos_transaction_item_addons (transaction_item_id, addon_id, group_id, group_name, addon_name, qty, unit_price) VALUES (?, ?, ?, ?, ?, ?, ?)',
                            [$itemId, $a['addon_id'], $a['group_id'], $a['group_name'], $a['name'], $a['qty'], $a['unit_price']]
                        );
                    }
                }

                foreach ($order['requirements'] as $invId => $qty) {
                    $row = $ledger->row($invId);
                    $this->db->run(
                        'INSERT INTO pos_transaction_stock_lines (transaction_id, inventory_item_id, item_name, unit_code, qty) VALUES (?, ?, ?, ?, ?)',
                        [$id, $invId, $row['name'], $row['unit_code'], $qty]
                    );
                    if (!$immediate) {
                        $this->db->run(
                            'INSERT INTO pos_stock_reservations (outlet_id, transaction_id, inventory_item_id, qty, expires_at) VALUES (?, ?, ?, ?, ?)',
                            [$outletId, $id, $invId, $qty, $expires]
                        );
                    }
                }
                if ($immediate) {
                    $this->deductStock($id, $number, $ledger, $order['requirements']);
                }

                $this->db->run(
                    'INSERT INTO pos_payments (transaction_id, method_code, amount, amount_tendered, change_amount, status, confirmed_by, confirmed_by_name, confirmed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ' . ($immediate ? 'UTC_TIMESTAMP()' : 'NULL') . ')',
                    [$id, $method, $order['total'], $tendered, $change, $immediate ? 'confirmed' : 'pending', $immediate ? $this->actor->userId : null, $immediate ? $this->actor->name : null]
                );
                $this->audit->record($channel === 'manual' ? 'transaction.manual_created' : 'transaction.created', 'transaction', $id, $number, [
                    'total' => $order['total'], 'method' => $method, 'order_type' => $orderType, 'status' => $immediate ? 'paid' : 'pending_payment',
                    'discount' => $order['discount_amount'], 'lines' => count($order['lines']),
                ] + ($when !== null ? ['transaction_date' => $when['local']] : []));

                return $id;
            });
        } catch (\PDOException $e) {
            // Double tap: the same idempotency key won a moment earlier.
            $row = Db::isDuplicateKey($e) ? $this->db->one('SELECT id FROM pos_transactions WHERE idempotency_key = ?', [$key]) : null;
            if ($row === null) {
                throw $e;
            }
            $id = (int) $row['id'];
        }

        return $this->get($id);
    }

    /**
     * Date (required in the form, default today) and optional time "HH:MM" of a manual input,
     * in the time of the outlet. Not in the future, at most 366 days back. Without a time:
     * now for today, 12:00 for an earlier day.
     *
     * @return array{utc: string, local: string, date: string, past_day: bool, sent: array{0: mixed, 1: ?string}}|null
     */
    private function manualMoment(Input $in): ?array
    {
        $today = Support::today();
        $tz = Support::timezone();
        $now = new \DateTimeImmutable('now', $tz);
        // The form always sends it (pre-filled with today); an older API client without the field gets today.
        $date = $in->raw('transaction_date') === null ? $today : $in->date('transaction_date', true, 'Tanggal transaksi');
        $time = $in->str('transaction_time', 5, false, 'Jam transaksi');
        if ($time !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $in->error('transaction_time', 'Jam transaksi tidak valid (contoh 14:30).');

            return null;
        }
        if ($date === null) {
            return null;
        }
        if ($date > $today) {
            $in->error('transaction_date', 'Tanggal transaksi tidak boleh melewati hari ini.');

            return null;
        }
        if ($date < Outlet::addDays($today, -366)) {
            $in->error('transaction_date', 'Tanggal transaksi maksimal 1 tahun ke belakang.');

            return null;
        }
        $local = $time !== null
            // A time before the cutoff (e.g. 00:30) is in the night that still belongs to this business date.
            ? (new \DateTimeImmutable(Outlet::moment($date, $time), new \DateTimeZone('UTC')))->setTimezone($tz)
            : ($date === $today ? $now : new \DateTimeImmutable($date . ' 12:00:00', $tz));
        if ($local > $now->modify('+2 minutes')) {
            $in->error('transaction_time', 'Jam transaksi belum terjadi. Isi jam yang sudah lewat.');

            return null;
        }

        return [
            'utc' => $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'local' => $local->format('Y-m-d H:i'),
            'date' => $date,
            'past_day' => $date < $today,
            'sent' => [$in->raw('transaction_date'), $time],
        ];
    }

    /** @param array<int, string> $requirements */
    private function deductStock(int $transactionId, string $number, StockLedger $ledger, array $requirements): void
    {
        foreach ($requirements as $invId => $qty) {
            $movement = $ledger->post([
                'item_id' => $invId,
                'type' => 'sale_out',
                'qty_change' => Decimal::negate($qty),
                'source_type' => 'pos_transaction',
                'source_id' => $transactionId,
                'source_ref' => $number,
                'ref_key' => 'pos_sale:' . $transactionId . ':item:' . $invId,
                'user_id' => $this->actor->userId,
                'user_name' => $this->actor->name,
            ]);
            $this->db->run('UPDATE pos_transaction_stock_lines SET movement_id = ? WHERE transaction_id = ? AND inventory_item_id = ?', [$movement, $transactionId, $invId]);
        }
    }

    // ================================================================ QRIS confirmation / cancel

    /** Cashier saw the money arrive in the merchant app. */
    public function confirmPayment(int $id): array
    {
        $this->actor->require('pos.sell');
        $this->expireStale();
        $this->db->transaction(function () use ($id): void {
            $t = $this->lockTxn($id);
            $this->guardOwn($t);
            if (!in_array($t['status'], ['pending_payment', 'expired'], true)) {
                throw ApiException::conflict('Transaksi ini berstatus "' . self::STATUS_LABELS[$t['status']] . '", tidak menunggu pembayaran.', 'invalid_status');
            }
            if (strtotime((string) $t['created_at'] . ' UTC') < time() - 86400) {
                throw ApiException::conflict('Transaksi QRIS lebih dari 24 jam tidak dapat dikonfirmasi. Buat transaksi baru.', 'too_old');
            }
            $requirements = [];
            foreach ($this->db->all('SELECT inventory_item_id, qty FROM pos_transaction_stock_lines WHERE transaction_id = ?', [$id]) as $l) {
                $requirements[(int) $l['inventory_item_id']] = Decimal::round((string) $l['qty'], 4);
            }
            $ledger = new StockLedger($this->db, (int) $t['outlet_id']);
            $ledger->lock(array_keys($requirements), $id);
            $ledger->assertAvailable($requirements);
            $this->deductStock($id, (string) $t['txn_no'], $ledger, $requirements);
            $this->db->run("UPDATE pos_stock_reservations SET status = 'consumed', released_at = UTC_TIMESTAMP() WHERE transaction_id = ? AND status = 'active'", [$id]);
            $this->db->run(
                "UPDATE pos_transactions SET status = 'paid', paid_at = UTC_TIMESTAMP(), confirmed_by = ?, confirmed_by_name = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $id]
            );
            $this->db->run(
                "UPDATE pos_payments SET status = 'confirmed', confirmed_by = ?, confirmed_by_name = ?, confirmed_at = UTC_TIMESTAMP() WHERE transaction_id = ? AND status = 'pending'",
                [$this->actor->userId, $this->actor->name, $id]
            );
            $this->audit->record('transaction.qris_confirmed', 'transaction', $id, (string) $t['txn_no'], ['total' => $t['total'], 'was' => $t['status']]);
        });

        return $this->get($id);
    }

    public function cancel(int $id, array $data): array
    {
        $this->actor->require('pos.sell');
        $reason = (new Input($data))->str('reason', 255, false, 'Alasan');
        $this->db->transaction(function () use ($id, $reason): void {
            $t = $this->lockTxn($id);
            $this->guardOwn($t);
            if (!in_array($t['status'], ['pending_payment', 'expired'], true)) {
                throw ApiException::conflict('Hanya transaksi yang menunggu pembayaran yang dapat dibatalkan di sini. Transaksi lunas memakai Void.', 'invalid_status');
            }
            $this->db->run("UPDATE pos_stock_reservations SET status = 'released', released_at = UTC_TIMESTAMP() WHERE transaction_id = ? AND status = 'active'", [$id]);
            $this->db->run(
                "UPDATE pos_transactions SET status = 'cancelled', cancelled_at = UTC_TIMESTAMP(), cancelled_by_name = ?, cancel_reason = ? WHERE id = ?",
                [$this->actor->name, $reason, $id]
            );
            $this->db->run("UPDATE pos_payments SET status = 'cancelled' WHERE transaction_id = ? AND status = 'pending'", [$id]);
            $this->audit->record('transaction.cancelled', 'transaction', $id, (string) $t['txn_no'], ['reason' => $reason]);
        });

        return $this->get($id);
    }

    // ================================================================ void (paid → voided, stock back)

    public function void(int $id, array $data): array
    {
        $this->actor->require('transactions.void', 'Anda tidak memiliki izin membatalkan transaksi lunas.');
        $in = new Input($data);
        $reason = $in->str('reason', 255, true, 'Alasan pembatalan');
        $in->done();

        $this->db->transaction(function () use ($id, $reason): void {
            $t = $this->lockTxn($id);
            if ($t['status'] !== 'paid') {
                throw ApiException::conflict('Hanya transaksi lunas yang dapat di-void.', 'invalid_status');
            }
            $lines = $this->db->all('SELECT * FROM pos_transaction_stock_lines WHERE transaction_id = ? AND movement_id IS NOT NULL AND reversal_movement_id IS NULL', [$id]);
            $ledger = new StockLedger($this->db, (int) $t['outlet_id']);
            $ledger->lock(array_map(static fn (array $l): int => (int) $l['inventory_item_id'], $lines));
            foreach ($lines as $l) {
                $reversal = $ledger->post([
                    'item_id' => (int) $l['inventory_item_id'],
                    'type' => 'sale_reversal',
                    'qty_change' => Decimal::round((string) $l['qty'], 4),
                    'source_type' => 'pos_void',
                    'source_id' => $id,
                    'source_ref' => $t['txn_no'],
                    'ref_key' => 'pos_void:' . $id . ':item:' . $l['inventory_item_id'],
                    'reverses' => (int) $l['movement_id'],
                    'reason' => $reason,
                    'user_id' => $this->actor->userId,
                    'user_name' => $this->actor->name,
                ]);
                $this->db->run('UPDATE pos_transaction_stock_lines SET reversal_movement_id = ? WHERE id = ?', [$reversal, (int) $l['id']]);
            }
            // Cash refunds come out of a drawer: the voider's open shift, else the original shift if still open.
            // Only for a cash sale that went INTO a drawer (has a shift): a manual input never did.
            $voidShift = null;
            if ($t['payment_method'] === 'cash' && $t['shift_id'] !== null) {
                $mine = $this->db->one('SELECT id FROM pos_shifts WHERE open_cashier_id = ? AND outlet_id = ?', [$this->actor->userId, (int) $t['outlet_id']]);
                $original = $t['shift_id'] !== null ? $this->db->one("SELECT id FROM pos_shifts WHERE id = ? AND status = 'open'", [(int) $t['shift_id']]) : null;
                $voidShift = $mine['id'] ?? $original['id'] ?? null;
            }
            $this->db->run(
                "UPDATE pos_transactions SET status = 'voided', voided_at = UTC_TIMESTAMP(), voided_by = ?, voided_by_name = ?, void_reason = ?, void_shift_id = ? WHERE id = ?",
                [$this->actor->userId, $this->actor->name, $reason, $voidShift, $id]
            );
            $this->db->run("UPDATE pos_payments SET status = 'refunded' WHERE transaction_id = ? AND status = 'confirmed'", [$id]);
            $this->audit->record('transaction.voided', 'transaction', $id, (string) $t['txn_no'], ['reason' => $reason, 'total' => $t['total'], 'method' => $t['payment_method'], 'stock_lines_reversed' => count($lines)]);
        });

        return $this->get($id);
    }

    public function markPrinted(int $id): array
    {
        $t = $this->db->one('SELECT * FROM pos_transactions WHERE id = ?', [$id]) ?? throw ApiException::notFound('Transaksi tidak ditemukan.');
        $this->guardVisible($t);
        $this->db->run('UPDATE pos_transactions SET print_count = print_count + 1 WHERE id = ?', [$id]);
        if ((int) $t['print_count'] >= 1) {
            $this->audit->record('transaction.reprinted', 'transaction', $id, (string) $t['txn_no'], ['count' => (int) $t['print_count'] + 1]);
        }

        return ['print_count' => (int) $t['print_count'] + 1];
    }

    // ================================================================ reading

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        $t = $this->db->one('SELECT * FROM pos_transactions WHERE id = ?', [$id]) ?? throw ApiException::notFound('Transaksi tidak ditemukan.');
        $this->guardVisible($t);
        $items = $this->db->all('SELECT * FROM pos_transaction_items WHERE transaction_id = ? ORDER BY line_no', [$id]);
        $addons = [];
        if ($items !== []) {
            foreach ($this->db->all('SELECT * FROM pos_transaction_item_addons WHERE transaction_item_id IN (' . implode(',', array_map(static fn (array $i): int => (int) $i['id'], $items)) . ') ORDER BY id') as $a) {
                $addons[(int) $a['transaction_item_id']][] = [
                    'addon_id' => (int) $a['addon_id'],
                    'group_name' => $a['group_name'],
                    'name' => $a['addon_name'],
                    'qty' => (int) $a['qty'],
                    'unit_price' => Decimal::trim((string) $a['unit_price']),
                ];
            }
        }
        $stock = $this->actor->can('stock.view') ? array_map(static fn (array $s): array => [
            'inventory_item_id' => (int) $s['inventory_item_id'],
            'name' => $s['item_name'],
            'unit' => $s['unit_code'],
            'qty' => Decimal::trim((string) $s['qty']),
            'deducted' => $s['movement_id'] !== null,
            'reversed' => $s['reversal_movement_id'] !== null,
        ], $this->db->all('SELECT * FROM pos_transaction_stock_lines WHERE transaction_id = ? ORDER BY item_name', [$id])) : [];
        $mine = (int) $t['cashier_id'] === $this->actor->userId;

        return self::summary($t, PaymentMethods::names($this->db)) + [
            'customer_phone' => $t['customer_phone'],
            'order_note' => $t['order_note'],
            'subtotal' => Decimal::trim((string) $t['subtotal']),
            'discount_type' => $t['discount_type'],
            'discount_value' => Decimal::trim((string) $t['discount_value']),
            'discount_amount' => Decimal::trim((string) $t['discount_amount']),
            'amount_tendered' => $t['amount_tendered'] !== null ? Decimal::trim((string) $t['amount_tendered']) : null,
            'change_amount' => $t['change_amount'] !== null ? Decimal::trim((string) $t['change_amount']) : null,
            'reservation_expires_at' => $t['reservation_expires_at'],
            'confirmed_by_name' => $t['confirmed_by_name'],
            'cancel_reason' => $t['cancel_reason'],
            'cancelled_by_name' => $t['cancelled_by_name'],
            'voided_at' => $t['voided_at'],
            'voided_by_name' => $t['voided_by_name'],
            'void_reason' => $t['void_reason'],
            'print_count' => (int) $t['print_count'],
            'items' => array_map(static fn (array $i): array => [
                'product_id' => (int) $i['product_id'],
                'variant_id' => $i['variant_id'] === null ? null : (int) $i['variant_id'],
                'product_name' => $i['product_name'],
                'variant_name' => $i['variant_name'],
                'category_name' => $i['category_name'],
                'qty' => (int) $i['qty'],
                'unit_price' => Decimal::trim((string) $i['unit_price']),
                'addons_per_unit' => Decimal::trim((string) $i['addons_per_unit']),
                'line_total' => Decimal::trim((string) $i['line_total']),
                'note' => $i['note'],
                'addons' => $addons[(int) $i['id']] ?? [],
                'bom' => json_decode((string) $i['bom_snapshot'], true),
            ], $items),
            'stock_lines' => $stock,
            'can' => [
                'confirm' => in_array($t['status'], ['pending_payment', 'expired'], true) && $this->actor->can('pos.sell') && ($mine || $this->actor->can('transactions.view_all')),
                'cancel' => in_array($t['status'], ['pending_payment', 'expired'], true) && $this->actor->can('pos.sell') && ($mine || $this->actor->can('transactions.view_all')),
                'void' => $t['status'] === 'paid' && $this->actor->can('transactions.void'),
                'print' => $t['status'] === 'paid',
            ],
        ];
    }

    /**
     * @param array<string, mixed>  $t
     * @param array<string, string> $methodNames code → name (PaymentMethods::names)
     */
    public static function summary(array $t, array $methodNames = []): array
    {
        $type = $t['order_type'] ?? null;
        $method = (string) $t['payment_method'];

        return [
            'id' => (int) $t['id'],
            'number' => $t['txn_no'],
            'outlet_name' => Outlet::name($t['outlet_id']),
            'business_date' => $t['business_date'],
            'channel' => $t['channel'],
            'order_type' => $type,
            'order_type_label' => $type !== null ? (self::ORDER_TYPES[$type] ?? $type) : null,
            'status' => $t['status'],
            'status_label' => self::STATUS_LABELS[$t['status']] ?? $t['status'],
            'payment_method' => $method,
            'payment_method_name' => $methodNames[$method] ?? ($method === 'cash' ? 'Tunai' : ($method === 'qris' ? 'QRIS' : $method)),
            'payment_kind' => PaymentMethods::kind($method),
            'total' => Decimal::trim((string) $t['total']),
            'cashier_id' => (int) $t['cashier_id'],
            'cashier_name' => $t['cashier_name'],
            'customer_name' => $t['customer_name'],
            'shift_id' => $t['shift_id'] === null ? null : (int) $t['shift_id'],
            'created_at' => $t['created_at'],
            'paid_at' => $t['paid_at'],
            'entered_at' => $t['entered_at'] ?? null,
            'item_count' => isset($t['item_count']) ? (int) $t['item_count'] : null,
            'items_text' => $t['items_text'] ?? null,
        ];
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, sum: string} */
    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $this->actor->require('transactions.view_own', 'Anda tidak memiliki izin melihat transaksi.');
        $where = [Outlet::sql('t.outlet_id')];
        $params = [];
        if (!$this->actor->can('transactions.view_all') || ($f['mine'] ?? false)) {
            $where[] = 't.cashier_id = ?';
            $params[] = $this->actor->userId;
        } elseif (!empty($f['cashier_id'])) {
            $where[] = 't.cashier_id = ?';
            $params[] = (int) $f['cashier_id'];
        }
        if (!empty($f['from']) && !empty($f['to'])) {
            $where[] = 't.business_date BETWEEN ? AND ?';
            array_push($params, (string) $f['from'], (string) $f['to']);
        }
        if (!empty($f['status'])) {
            $statuses = array_values(array_intersect(explode(',', (string) $f['status']), array_keys(self::STATUS_LABELS)));
            if ($statuses !== []) {
                $where[] = 't.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
                array_push($params, ...$statuses);
            }
        }
        if (!empty($f['method']) && isset(PaymentMethods::names($this->db)[$f['method']])) {
            $where[] = 't.payment_method = ?';
            $params[] = $f['method'];
        }
        if (!empty($f['order_type']) && isset(self::ORDER_TYPES[$f['order_type']])) {
            $where[] = 't.order_type = ?';
            $params[] = $f['order_type'];
        }
        if (!empty($f['channel']) && in_array($f['channel'], ['pos', 'manual'], true)) {
            $where[] = 't.channel = ?';
            $params[] = $f['channel'];
        }
        if (!empty($f['shift_id'])) {
            $where[] = 't.shift_id = ?';
            $params[] = (int) $f['shift_id'];
        }
        if (!empty($f['search'])) {
            $like = Support::like((string) $f['search']);
            $where[] = '(t.txn_no LIKE ? OR t.customer_name LIKE ? OR EXISTS (SELECT 1 FROM pos_transaction_items x WHERE x.transaction_id = t.id AND x.product_name LIKE ?))';
            array_push($params, $like, $like, $like);
        }
        $sql = 'WHERE ' . implode(' AND ', $where);
        $agg = $this->db->one("SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN t.status = 'paid' THEN t.total ELSE 0 END), 0) AS s FROM pos_transactions t $sql", $params);
        $rows = $this->db->all(
            "SELECT t.*, (SELECT SUM(qty) FROM pos_transaction_items i WHERE i.transaction_id = t.id) AS item_count,
                    (SELECT GROUP_CONCAT(CONCAT(i.qty, '× ', i.product_name, COALESCE(CONCAT(' (', i.variant_name, ')'), '')) ORDER BY i.line_no SEPARATOR ', ')
                       FROM pos_transaction_items i WHERE i.transaction_id = t.id) AS items_text
             FROM pos_transactions t $sql ORDER BY t.created_at DESC, t.id DESC LIMIT $limit OFFSET $offset",
            $params
        );

        return [
            'items' => array_map(fn (array $t): array => self::summary($t, PaymentMethods::names($this->db)), $rows),
            'total' => (int) $agg['n'],
            'sum' => Decimal::trim((string) $agg['s']),
            'page' => $page,
            'per_page' => $limit,
        ];
    }

    /** QRIS orders still waiting (for the cashier screen). @return list<array<string, mixed>> */
    public function pending(): array
    {
        $this->actor->require('pos.sell');
        $this->expireStale();
        $all = $this->actor->can('transactions.view_all');

        $names = PaymentMethods::names($this->db);

        return array_map(static fn (array $t): array => self::summary($t, $names) + ['reservation_expires_at' => $t['reservation_expires_at']], $this->db->all(
            'SELECT * FROM pos_transactions WHERE ' . Outlet::sql() . " AND status IN ('pending_payment','expired') AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY"
            . ($all ? '' : ' AND cashier_id = ?') . ' ORDER BY id DESC LIMIT 50',
            $all ? [] : [$this->actor->userId]
        ));
    }

    // ================================================================ guards

    /** @return array<string, mixed> */
    private function lockTxn(int $id): array
    {
        $t = $this->db->one('SELECT * FROM pos_transactions WHERE id = ? FOR UPDATE', [$id]);
        if ($t === null) {
            throw ApiException::notFound('Transaksi tidak ditemukan.');
        }
        $this->guardVisible($t);

        return $t;
    }

    /** @param array<string, mixed> $t */
    private function guardVisible(array $t): void
    {
        Outlet::check($t['outlet_id'], 'Transaksi tidak ditemukan.');
        $mine = (int) $t['cashier_id'] === $this->actor->userId;
        if (!$this->actor->can('transactions.view_all') && !($mine && $this->actor->can('transactions.view_own'))) {
            throw ApiException::notFound('Transaksi tidak ditemukan.');
        }
    }

    /** @param array<string, mixed> $t */
    private function guardOwn(array $t): void
    {
        if ((int) $t['cashier_id'] !== $this->actor->userId && !$this->actor->can('transactions.view_all')) {
            throw ApiException::forbidden('Transaksi ini milik kasir lain.', 'not_owner');
        }
    }
}
