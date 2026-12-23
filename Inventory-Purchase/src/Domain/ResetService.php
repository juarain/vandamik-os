<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Domain;

use VanDamik\Inventory\Auth\Actor;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Decimal;
use VanDamik\Inventory\Core\Input;
use VanDamik\Inventory\Core\Outlet;
use VanDamik\Inventory\Core\Upload;

/**
 * Owner-only "Reset Data": HARD delete of chosen kinds of transaction data.
 *
 * Never touched: user accounts (Portal), settings, units, categories, raw materials,
 * suppliers, POS menu/BOM. Everything runs in one database transaction in an order the
 * foreign keys accept, so no orphan rows are left; uploaded receipt photos are removed after
 * the commit. The reset itself is written to the audit log afterwards.
 */
final class ResetService
{
    public const TARGETS = ['request_orders', 'purchases', 'adjustments', 'stock_history', 'audit_logs'];
    public const CONFIRM_WORD = 'HAPUS';

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly string $receiptDir,
    ) {
    }

    /** How many rows each choice would delete (shown before the Owner confirms). @return array<string, int> */
    public function counts(): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data.');
        $o = Outlet::sql();
        $n = fn (string $sql): int => (int) $this->db->scalar($sql);

        return [
            'request_orders' => $this->tableExists('inventory_request_orders') ? $n('SELECT COUNT(*) FROM inventory_request_orders WHERE ' . $o) : 0,
            'purchases' => $n('SELECT COUNT(*) FROM inventory_purchases WHERE ' . $o),
            'adjustments' => $n('SELECT COUNT(*) FROM inventory_adjustments WHERE ' . $o),
            'stock_history' => $n('SELECT COUNT(*) FROM inventory_stock_movements WHERE ' . $o),
            'audit_logs' => $n('SELECT COUNT(*) FROM inventory_audit_logs WHERE ' . $o),
            'items_with_stock' => $n('SELECT COUNT(*) FROM inventory_stock_balances WHERE on_hand > 0 AND ' . $o),
        ];
    }

    /** @return array{deleted: array<string, int>, stock_mode: ?string} */
    public function reset(array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data.');
        $in = new Input($data);
        $targets = array_values(array_unique(array_filter((array) $in->raw('targets'), static fn ($t): bool => is_string($t))));
        $stockMode = $in->enum('stock_mode', ['keep', 'zero'], 'keep', 'Stok setelah riwayat dihapus');
        $confirm = trim((string) $in->raw('confirm'));
        $unknown = array_diff($targets, self::TARGETS);
        if ($targets === [] || $unknown !== []) {
            $in->error('targets', 'Pilih data yang ingin dihapus.');
        }
        if (strtoupper($confirm) !== self::CONFIRM_WORD) {
            $in->error('confirm', 'Ketik ' . self::CONFIRM_WORD . ' untuk mengonfirmasi.');
        }
        $in->done();
        $want = array_flip($targets);
        $outletId = Outlet::id(); // only the chosen outlet is ever reset
        $before = $this->counts();

        $files = [];
        $deleted = $this->db->transaction(function () use ($want, $stockMode, $outletId, &$files): array {
            $deleted = [];
            $o = 'outlet_id = ' . $outletId;
            $purchases = '(SELECT id FROM inventory_purchases WHERE ' . $o . ')';
            $hasRo = $this->tableExists('inventory_request_orders');
            $hasPos = $this->tableExists('pos_transaction_stock_lines');

            if (isset($want['request_orders']) && $hasRo) {
                $this->db->run('DELETE FROM inventory_request_order_items WHERE request_order_id IN (SELECT id FROM inventory_request_orders WHERE ' . $o . ')');
                $deleted['request_orders'] = $this->db->run('DELETE FROM inventory_request_orders WHERE ' . $o);
            }
            if (isset($want['purchases'])) {
                $files = array_values(array_filter(array_column($this->db->all('SELECT receipt_file FROM inventory_purchases WHERE receipt_file IS NOT NULL AND ' . $o), 'receipt_file')));
                if ($hasRo) {
                    // Plans keep their "already processed" status; only the link goes.
                    $this->db->run('UPDATE inventory_request_orders SET purchase_id = NULL WHERE purchase_id IN ' . $purchases);
                }
                $this->db->run('DELETE FROM inventory_receiving_items WHERE receiving_id IN (SELECT id FROM inventory_receivings WHERE purchase_id IN ' . $purchases . ')');
                $this->db->run('DELETE FROM inventory_receivings WHERE purchase_id IN ' . $purchases);
                $this->db->run('DELETE FROM inventory_purchase_status_logs WHERE purchase_id IN ' . $purchases);
                $this->db->run('DELETE FROM inventory_purchase_items WHERE purchase_id IN ' . $purchases);
                $deleted['purchases'] = $this->db->run('DELETE FROM inventory_purchases WHERE ' . $o);
            }
            if (isset($want['adjustments'])) {
                $deleted['adjustments'] = $this->db->run('DELETE FROM inventory_adjustments WHERE ' . $o);
            }
            if (isset($want['stock_history'])) {
                // Detach every document that points at a ledger row, then empty the ledger.
                $this->db->run('UPDATE inventory_receiving_items SET movement_id = NULL, reversal_movement_id = NULL WHERE receiving_id IN (SELECT id FROM inventory_receivings WHERE purchase_id IN ' . $purchases . ')');
                $this->db->run('UPDATE inventory_adjustments SET movement_id = NULL WHERE ' . $o);
                if ($hasPos) {
                    $this->db->run('UPDATE pos_transaction_stock_lines SET movement_id = NULL, reversal_movement_id = NULL WHERE transaction_id IN (SELECT id FROM pos_transactions WHERE ' . $o . ')');
                }
                $this->db->run('UPDATE inventory_stock_balances SET last_movement_id = NULL WHERE ' . $o);
                $this->db->run('UPDATE inventory_stock_movements SET reverses_movement_id = NULL WHERE reverses_movement_id IS NOT NULL AND ' . $o);
                $deleted['stock_history'] = $this->db->run('DELETE FROM inventory_stock_movements WHERE ' . $o);
                if ($stockMode === 'zero') {
                    $this->db->run('UPDATE inventory_stock_balances SET on_hand = 0, updated_at = UTC_TIMESTAMP() WHERE ' . $o);
                } else {
                    $this->reopenBalances($outletId);
                }
            }
            if (isset($want['audit_logs'])) {
                $deleted['audit_logs'] = $this->db->run('DELETE FROM inventory_audit_logs WHERE ' . $o);
            }

            return $deleted;
        });

        foreach ($files as $name) {
            if (Upload::isSafeName($name)) {
                @unlink($this->receiptDir . '/' . $name);
            }
        }
        // Written after the delete, so even "Log aktivitas" resets leave a trace of who reset what.
        $this->audit->record('data.reset', 'settings', null, 'Reset Data Inventory', [
            'outlet' => Outlet::name($outletId),
            'targets' => array_keys($want), 'stock_mode' => isset($want['stock_history']) ? $stockMode : null, 'deleted' => $deleted, 'before' => $before,
        ]);

        return ['deleted' => $deleted, 'stock_mode' => isset($want['stock_history']) ? $stockMode : null];
    }

    /** History emptied, stock kept: each item with stock gets one "Stok awal" row equal to its balance (ledger stays consistent). */
    private function reopenBalances(int $outletId): void
    {
        $rows = $this->db->all(
            'SELECT b.item_id, b.on_hand, i.name, u.code AS unit_code FROM inventory_stock_balances b
             JOIN inventory_items i ON i.id = b.item_id JOIN inventory_units u ON u.id = i.base_unit_id
             WHERE b.outlet_id = ? AND b.on_hand > 0 ORDER BY b.item_id FOR UPDATE',
            [$outletId]
        );
        $stamp = gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
        foreach ($rows as $r) {
            $qty = Decimal::round((string) $r['on_hand'], 4);
            $id = $this->db->insert(
                "INSERT INTO inventory_stock_movements
                   (outlet_id, item_id, movement_type, qty_change, balance_after, source_module, source_type, source_ref, ref_key, reason, item_name, unit_code, created_by, created_by_name)
                 VALUES (?, ?, 'opening', ?, ?, 'inventory', 'reset', 'Reset data', ?, 'Stok saat reset data (riwayat sebelumnya dihapus)', ?, ?, ?, ?)",
                [$outletId, (int) $r['item_id'], $qty, $qty, 'reset:' . $stamp . ':o' . $outletId . ':item:' . $r['item_id'], $r['name'], $r['unit_code'], $this->actor->userId, $this->actor->name]
            );
            $this->db->run('UPDATE inventory_stock_balances SET last_movement_id = ?, updated_at = UTC_TIMESTAMP() WHERE outlet_id = ? AND item_id = ?', [$id, $outletId, (int) $r['item_id']]);
        }
    }

    private function tableExists(string $table): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) > 0;
    }
}
