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
 * Cashflow settings of one outlet, kept on its balance row (cashflow_accounts):
 *
 *   opening_date     = start_date: automatic recording starts on this business date (POS sales, shift cash,
 *                      purchases, Food Waste)
 *   opening_balance  = the money the outlet had at the start of that day
 *
 * The balance row of another outlet is made the first time it is needed, starting on the day the outlet was created.
 */
final class Settings
{
    /** @var array<string, array<string, mixed>> per database connection and outlet (tests run several) */
    private static array $cache = [];

    /** @return array{start_date: string, main_account: int} */
    public static function all(Db $db, ?int $outletId = null): array
    {
        $outletId ??= (int) Outlet::current()['id'];
        $key = spl_object_hash($db) . ':' . $outletId;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $find = static fn (): ?array => $db->one('SELECT id, opening_date FROM cashflow_accounts WHERE outlet_id = ? AND is_active = 1 ORDER BY sort_order, id LIMIT 1', [$outletId]);
        $a = $find();
        if ($a === null) {
            $start = null;
            try {
                $created = $db->scalar('SELECT created_at FROM outlets WHERE id = ?', [$outletId]);
                $start = is_string($created) ? Outlet::businessDate($created, $outletId) : null;
            } catch (\PDOException) {
                // Portal tables without outlets: start today.
            }
            // IGNORE: two first requests at once make only one row (unique name).
            $db->run("INSERT IGNORE INTO cashflow_accounts (outlet_id, name, account_type, opening_balance, opening_date, sort_order) VALUES (?, ?, 'cash', 0, ?, 10)",
                [$outletId, $outletId === 1 ? 'Saldo Kas' : 'Saldo Kas cabang ' . $outletId, $start ?? Outlet::businessDate(null, $outletId)]);
            $a = $find() ?? throw ApiException::unavailable('Saldo kas belum siap. Muat ulang halaman.', 'balance_missing');
        }

        return self::$cache[$key] = ['start_date' => (string) $a['opening_date'], 'main_account' => (int) $a['id']];
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /** @return array{start_date: string, opening_balance: int, balance: int, outlet_name: string} */
    public static function view(Db $db): array
    {
        $outletId = Outlet::id();
        $s = self::all($db, $outletId);
        $a = $db->one('SELECT opening_balance FROM cashflow_accounts WHERE id = ?', [$s['main_account']]);

        return [
            'start_date' => $s['start_date'],
            'opening_balance' => (int) ($a['opening_balance'] ?? 0),
            'balance' => (new Ledger($db))->balance($s['main_account']),
            'outlet_name' => (string) Outlet::name($outletId),
        ];
    }

    /** @param array<string, mixed> $data start_date, opening_balance */
    public static function update(Db $db, Actor $actor, Audit $audit, array $data): array
    {
        $actor->require('settings.manage', 'Hanya Owner yang dapat mengubah pengaturan Cashflow.');
        $in = new Input($data);
        $before = self::view($db);
        $start = $in->date('start_date', true, 'Tanggal mulai');
        if ($start !== null && $start > Support::today()) {
            $in->error('start_date', 'Tanggal mulai tidak boleh di masa depan.');
        }
        $raw = $in->raw('opening_balance');
        $opening = $raw === null || $raw === '' || $raw === 0 || $raw === '0' ? 0 : (Ledger::amount($in, 'opening_balance', 'Saldo awal') ?? 0);
        $in->done();

        $id = self::all($db)['main_account'];
        $db->run('UPDATE cashflow_accounts SET opening_balance = ?, opening_date = ? WHERE id = ?', [$opening, $start, $id]);
        self::forget();
        $changed = [];
        foreach (['start_date' => $start, 'opening_balance' => $opening] as $key => $value) {
            if ($before[$key] !== $value) {
                $changed[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        if ($changed !== []) {
            $audit->record('settings.updated', 'settings', null, 'Pengaturan Cashflow', $changed);
        }

        return self::view($db);
    }
}
