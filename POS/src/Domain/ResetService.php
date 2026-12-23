<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Input;
use VanDamik\Pos\Core\Outlet;

/**
 * Owner-only "Reset Data" for POS: HARD delete of the chosen kinds of data.
 *
 * Never touched: user accounts (Portal), POS settings, payment methods in use, products,
 * categories, variants, add-ons, BOM, and the shared stock (owned by Inventory — its
 * history is reset there). One database transaction, children before parents, so no orphan
 * rows remain; the reset itself is written to the audit log afterwards. Only the CHOSEN outlet is reset.
 */
final class ResetService
{
    public const TARGETS = ['transactions', 'shifts', 'audit_logs'];
    public const CONFIRM_WORD = 'HAPUS';

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data.');
        $here = Outlet::sql();
        $n = fn (string $sql): int => (int) $this->db->scalar($sql . $here);

        return [
            'transactions' => $n('SELECT COUNT(*) FROM pos_transactions WHERE '),
            'shifts' => $n('SELECT COUNT(*) FROM pos_shifts WHERE '),
            'open_shifts' => $n("SELECT COUNT(*) FROM pos_shifts WHERE status = 'open' AND "),
            'pending_qris' => $n("SELECT COUNT(*) FROM pos_transactions WHERE status = 'pending_payment' AND "),
            'audit_logs' => $n('SELECT COUNT(*) FROM pos_audit_logs WHERE '),
        ];
    }

    /** @return array{deleted: array<string, int>} */
    public function reset(array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data.');
        $in = new Input($data);
        $targets = array_values(array_unique(array_filter((array) $in->raw('targets'), static fn ($t): bool => is_string($t))));
        if ($targets === [] || array_diff($targets, self::TARGETS) !== []) {
            $in->error('targets', 'Pilih data yang ingin dihapus.');
        }
        if (strtoupper(trim((string) $in->raw('confirm'))) !== self::CONFIRM_WORD) {
            $in->error('confirm', 'Ketik ' . self::CONFIRM_WORD . ' untuk mengonfirmasi.');
        }
        $in->done();
        $want = array_flip($targets);
        $outletId = Outlet::id();
        $before = $this->counts();

        $deleted = $this->db->transaction(function () use ($want, $outletId): array {
            $deleted = [];
            $txns = 'SELECT id FROM pos_transactions WHERE outlet_id = ' . $outletId;
            if (isset($want['transactions'])) {
                // Stock is NOT given back: the ledger in Inventory keeps the sales (reset it there if wanted).
                $this->db->run("DELETE FROM pos_stock_reservations WHERE transaction_id IN ($txns)");
                $this->db->run("DELETE FROM pos_payments WHERE transaction_id IN ($txns)");
                $this->db->run("DELETE FROM pos_transaction_item_addons WHERE transaction_item_id IN (SELECT id FROM pos_transaction_items WHERE transaction_id IN ($txns))");
                $this->db->run("DELETE FROM pos_transaction_items WHERE transaction_id IN ($txns)");
                $this->db->run("DELETE FROM pos_transaction_stock_lines WHERE transaction_id IN ($txns)");
                $deleted['transactions'] = $this->db->run('DELETE FROM pos_transactions WHERE outlet_id = ?', [$outletId]);
                // Payment methods that were only kept for old receipts can go now.
                foreach ($this->db->all('SELECT code, settings FROM pos_payment_methods') as $m) {
                    $s = json_decode((string) $m['settings'], true) ?: [];
                    if (!empty($s['deleted']) && (int) $this->db->scalar('SELECT COUNT(*) FROM pos_payments WHERE method_code = ?', [$m['code']]) === 0) {
                        $this->db->run('DELETE FROM pos_payment_methods WHERE code = ?', [$m['code']]);
                    }
                }
            }
            if (isset($want['shifts'])) {
                $this->db->run('UPDATE pos_transactions SET shift_id = NULL WHERE outlet_id = ? AND shift_id IS NOT NULL', [$outletId]);
                $this->db->run('UPDATE pos_transactions SET void_shift_id = NULL WHERE outlet_id = ? AND void_shift_id IS NOT NULL', [$outletId]);
                $this->db->run('DELETE FROM pos_shift_cash_entries WHERE shift_id IN (SELECT id FROM pos_shifts WHERE outlet_id = ?)', [$outletId]);
                $deleted['shifts'] = $this->db->run('DELETE FROM pos_shifts WHERE outlet_id = ?', [$outletId]);
            }
            if (isset($want['audit_logs'])) {
                $deleted['audit_logs'] = $this->db->run('DELETE FROM pos_audit_logs WHERE outlet_id = ?', [$outletId]);
            }

            return $deleted;
        });
        PaymentMethods::flush();
        $this->audit->record('data.reset', 'settings', null, 'Reset Data POS', ['targets' => array_keys($want), 'deleted' => $deleted, 'before' => $before]);

        return ['deleted' => $deleted];
    }
}
