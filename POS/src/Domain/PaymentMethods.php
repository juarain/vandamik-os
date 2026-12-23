<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Input;

/**
 * Payment methods.
 *
 *  cash  "Tunai" (built in): amount received + change, counted in the cash drawer. LOCKED: always on, never renamed,
 *        never deleted — refused here and by the database itself (CHECK chk_pos_pm_cash, FK from pos_system_methods).
 *  qris  "QRIS" (built in): reserved for a payment gateway (PaymentGateways). As long as no gateway is connected it is
 *        "Nonaktif", cannot be switched on and is not offered to the cashier. Old QRIS sales stay readable.
 *  other any method the Owner adds (Transfer Bank, Debit, …): the cashier checks the payment and confirms on the
 *        spot; never counted as cash in the drawer.
 *
 * A method already used by a transaction is hidden instead of removed (settings.deleted), so old receipts and reports
 * still show its name; an unused one is deleted for real.
 */
final class PaymentMethods
{
    public const SYSTEM = ['cash', 'qris'];

    /** @var array<string, string>|null */
    private static ?array $names = null;

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** code → name of every method ever defined (deleted ones too), for history and reports. @return array<string, string> */
    public static function names(Db $db): array
    {
        if (self::$names === null) {
            self::$names = ['cash' => 'Tunai', 'qris' => 'QRIS'];
            try {
                foreach ($db->all('SELECT code, name FROM pos_payment_methods') as $m) {
                    self::$names[(string) $m['code']] = (string) $m['name'];
                }
            } catch (\PDOException) {
                // not installed yet
            }
        }

        return self::$names;
    }

    public static function flush(): void
    {
        self::$names = null;
    }

    /** "cash" | "qris" | "other" */
    public static function kind(string $code): string
    {
        return in_array($code, self::SYSTEM, true) ? $code : 'other';
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT * FROM pos_payment_methods ORDER BY sort_order, name') as $m) {
            $s = json_decode((string) $m['settings'], true) ?: [];
            if (!empty($s['deleted'])) {
                continue;
            }
            $code = (string) $m['code'];
            $out[] = [
                'code' => $code,
                'name' => $m['name'],
                'kind' => self::kind($code),
                'is_system' => in_array($code, self::SYSTEM, true),
                'is_locked' => $code === 'cash',
                'is_active' => (bool) $m['is_active'] && ($code !== 'qris' || PaymentGateways::ready($this->db, 'qris')),
                'sort_order' => (int) $m['sort_order'],
                'instructions' => $code === 'qris' ? null : ($s['instructions'] ?? null),
                'gateway' => $code === 'qris' ? PaymentGateways::state($this->db, 'qris') : null,
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function create(array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat menambah metode pembayaran.');
        $in = new Input($data);
        $name = $in->str('name', 40, true, 'Nama metode');
        $instructions = $in->str('instructions', 500, false, 'Petunjuk untuk kasir');
        $active = $in->has('is_active') ? $in->bool('is_active') : true;
        if ($name !== null && $this->nameTaken($name, null)) {
            $in->error('name', 'Nama metode ini sudah ada.');
        }
        $in->done();

        $code = $this->newCode((string) $name);
        $sort = (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM pos_payment_methods');
        $this->db->run(
            'INSERT INTO pos_payment_methods (code, name, is_active, sort_order, settings, updated_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$code, $name, $active ? 1 : 0, $sort, json_encode(['kind' => 'other', 'instructions' => $instructions ?? ''], JSON_UNESCAPED_UNICODE), $this->actor->userId]
        );
        self::flush();
        $this->audit->record('payment_method.created', 'payment_method', $code, (string) $name, ['is_active' => $active]);

        return $this->list();
    }

    /** @return list<array<string, mixed>> */
    public function update(string $code, array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mengubah metode pembayaran.');
        $m = $this->find($code);
        if ($code === 'cash') {
            throw ApiException::conflict('Tunai adalah metode bawaan dan tidak dapat diubah.', 'method_locked');
        }
        if ($code === 'qris') {
            throw ApiException::conflict('QRIS belum dapat diatur karena belum terhubung ke penyedia pembayaran.', 'gateway_not_configured');
        }
        $s = json_decode((string) $m['settings'], true) ?: [];
        $in = new Input($data);
        $active = $in->has('is_active') ? $in->bool('is_active') : (bool) $m['is_active'];
        $name = $in->has('name') ? $in->str('name', 40, true, 'Nama metode') : (string) $m['name'];
        if ($in->has('instructions')) {
            $s['instructions'] = $in->str('instructions', 500, false, 'Petunjuk') ?? '';
        }
        if ($name !== null && $this->nameTaken($name, $code)) {
            $in->error('name', 'Nama metode ini sudah ada.');
        }
        $in->done();
        if (!$active && (bool) $m['is_active'] && $this->activeCount($code) === 0) {
            throw ApiException::validation(['is_active' => 'Minimal satu metode pembayaran harus aktif.']);
        }
        $this->db->run('UPDATE pos_payment_methods SET name = ?, is_active = ?, settings = ?, updated_by = ? WHERE code = ?', [$name, $active ? 1 : 0, json_encode($s, JSON_UNESCAPED_UNICODE), $this->actor->userId, $code]);
        self::flush();
        $this->audit->record('payment_method.updated', 'payment_method', $code, (string) $name, ['is_active' => $active, 'name' => $name !== $m['name'] ? ['from' => $m['name'], 'to' => $name] : null]);

        return $this->list();
    }

    /** @return list<array<string, mixed>> */
    public function delete(string $code): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat menghapus metode pembayaran.');
        $m = $this->find($code);
        if (in_array($code, self::SYSTEM, true)) {
            throw ApiException::conflict($m['name'] . ' adalah metode bawaan dan tidak dapat dihapus.', 'method_locked');
        }
        if ((bool) $m['is_active'] && $this->activeCount($code) === 0) {
            throw ApiException::validation(['code' => 'Minimal satu metode pembayaran harus aktif. Aktifkan metode lain dulu.']);
        }
        $used = (int) $this->db->scalar('SELECT COUNT(*) FROM pos_payments WHERE method_code = ?', [$code])
            + (int) $this->db->scalar('SELECT COUNT(*) FROM pos_transactions WHERE payment_method = ?', [$code]);
        if ($used > 0) {
            // Keep the row so old transactions still show its name; it disappears everywhere else.
            $s = json_decode((string) $m['settings'], true) ?: [];
            $s['deleted'] = true;
            $this->db->run('UPDATE pos_payment_methods SET is_active = 0, settings = ?, updated_by = ? WHERE code = ?', [json_encode($s, JSON_UNESCAPED_UNICODE), $this->actor->userId, $code]);
        } else {
            $this->db->run('DELETE FROM pos_payment_methods WHERE code = ?', [$code]);
        }
        self::flush();
        $this->audit->record('payment_method.deleted', 'payment_method', $code, (string) $m['name'], ['kept_for_history' => $used > 0]);

        return $this->list();
    }

    /** @return list<array<string, mixed>> */
    public function reorder(array $data): array
    {
        $this->actor->require('settings.manage', 'Hanya Owner yang dapat mengubah urutan metode pembayaran.');
        $codes = array_values(array_filter((array) ($data['codes'] ?? []), 'is_string'));
        $this->db->transaction(function () use ($codes): void {
            foreach ($codes as $i => $code) {
                $this->db->run('UPDATE pos_payment_methods SET sort_order = ? WHERE code = ?', [($i + 1) * 10, $code]);
            }
        });
        $this->audit->record('payment_method.reordered', 'payment_method', null, 'Urutan metode', ['codes' => $codes]);

        return $this->list();
    }

    // ----- helpers

    /** @return array<string, mixed> */
    private function find(string $code): array
    {
        $m = $this->db->one('SELECT * FROM pos_payment_methods WHERE code = ?', [$code]);
        $s = $m !== null ? (json_decode((string) $m['settings'], true) ?: []) : [];
        if ($m === null || !empty($s['deleted'])) {
            throw ApiException::notFound('Metode pembayaran tidak ditemukan.');
        }

        return $m;
    }

    /** Active methods other than $except (deleted ones are never active). */
    private function activeCount(string $except): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM pos_payment_methods WHERE code <> ? AND is_active = 1', [$except]);
    }

    private function nameTaken(string $name, ?string $except): bool
    {
        foreach ($this->db->all('SELECT code, name, settings FROM pos_payment_methods') as $m) {
            $s = json_decode((string) $m['settings'], true) ?: [];
            if (empty($s['deleted']) && $m['code'] !== $except && mb_strtolower(trim((string) $m['name'])) === mb_strtolower(trim($name))) {
                return true;
            }
        }

        return false;
    }

    /** "Transfer Bank" → "transfer-bank" (max 16, unique, never a built-in code). */
    private function newCode(string $name): string
    {
        $base = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name));
        $base = trim(substr(trim($base, '-'), 0, 13), '-');
        if ($base === '' || in_array($base, [...self::SYSTEM, 'order'], true)) {
            $base = 'bayar';
        }
        $code = $base;
        for ($i = 2; (int) $this->db->scalar('SELECT COUNT(*) FROM pos_payment_methods WHERE code = ?', [$code]) > 0; $i++) {
            $code = substr($base, 0, 13) . '-' . $i;
        }

        return $code;
    }
}
