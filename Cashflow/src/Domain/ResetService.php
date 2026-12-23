<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Auth\Actor;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Input;
use VanDamik\Cashflow\Core\Outlet;

/**
 * Owner-only "Reset Data": permanently deletes every Cashflow transaction (for example after
 * test transactions, or after the Owner reset POS data). The opening balance, categories, settings and the
 * activity log stay. POS sales and shift cash from the start date onward are recorded
 * again automatically on the next page load, because they still exist in POS. The same goes for Food Waste
 * of damaged-goods reports. Only the chosen outlet is reset.
 */
final class ResetService
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    public function counts(): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data Cashflow.');

        $o = Outlet::sql();

        return [
            'entries' => (int) $this->db->scalar('SELECT COUNT(*) FROM cashflow_entries WHERE ' . $o),
            'manual' => (int) $this->db->scalar("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'manual' AND $o"),
            'purchase' => (int) $this->db->scalar("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'purchase' AND $o"),
            'pos' => (int) $this->db->scalar("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'pos' AND $o"),
            'stock' => (int) $this->db->scalar("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'stock' AND $o"),
        ];
    }

    /** @param array<string, mixed> $data confirm = "RESET" */
    public function reset(array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mereset data Cashflow.');
        $in = new Input($data);
        $confirm = $in->str('confirm', 10, true, 'Konfirmasi');
        if ($confirm !== null && $confirm !== 'RESET') {
            $in->error('confirm', 'Ketik RESET (huruf besar) untuk melanjutkan.');
        }
        $in->done();
        $outletId = Outlet::id();
        $before = $this->counts();
        if ($this->actor->roleKey !== 'owner') {
            throw ApiException::forbidden('Hanya Owner yang dapat mereset data Cashflow.', 'permission_denied');
        }
        $this->db->transaction(function () use ($before, $outletId): void {
            // Self references first, otherwise InnoDB refuses to delete a row that another row points to.
            $this->db->run('UPDATE cashflow_entries SET reverses_entry_id = NULL WHERE reverses_entry_id IS NOT NULL AND outlet_id = ?', [$outletId]);
            $this->db->run('DELETE FROM cashflow_entries WHERE outlet_id = ?', [$outletId]);
            $this->audit->record('data.reset', 'settings', null, 'Reset Data Cashflow', ['deleted' => $before, 'outlet' => Outlet::name($outletId)]);
        });

        return ['deleted' => $before['entries']];
    }
}
