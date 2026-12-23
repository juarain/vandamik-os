<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Auth\Actor;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Input;

/**
 * Categories of cash that comes in or goes out of the drawer during a shift, outside sales
 * (Pemasukan: tambahan modal, …  Pengeluaran: biaya kurir, kebutuhan operasional, …).
 *
 *  - Owner/Admin (cash.categories) add, rename, sort, switch on/off and delete them in Backoffice.
 *  - The cashier only PICKS an active category; never adds, renames or deletes.
 *  - A category already used by a cash entry cannot be deleted (foreign key + check here):
 *    it is switched off instead, so the shift history keeps pointing at it.
 */
final class CashCategories
{
    public const KINDS = ['income' => 'Pemasukan', 'expense' => 'Pengeluaran'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    /** Active categories for the cashier screen. @return list<array<string, mixed>> */
    public function active(): array
    {
        if (!$this->actor->can('pos.sell') && !$this->actor->can('cash.categories')) {
            throw ApiException::forbidden('Anda tidak memiliki izin menggunakan kas shift.', 'permission_denied');
        }

        return array_map(self::row(...), $this->db->all('SELECT * FROM pos_cash_categories WHERE is_active = 1 ORDER BY kind, sort_order, name'));
    }

    /** Every category with how often it was used (Backoffice). @return list<array<string, mixed>> */
    public function all(): array
    {
        $this->actor->require('cash.categories', 'Hanya Owner atau Admin yang dapat mengelola kategori kas.');
        $rows = $this->db->all(
            'SELECT c.*, (SELECT COUNT(*) FROM pos_shift_cash_entries e WHERE e.category_id = c.id) AS used
             FROM pos_cash_categories c ORDER BY c.kind, c.is_active DESC, c.sort_order, c.name'
        );

        return array_map(static fn (array $r): array => self::row($r) + ['used' => (int) $r['used']], $rows);
    }

    public function create(array $data): array
    {
        $this->actor->require('cash.categories', 'Hanya Owner atau Admin yang dapat menambah kategori kas.');
        $in = new Input($data);
        $kind = $in->enum('kind', array_keys(self::KINDS), null, 'Jenis');
        $name = $this->name($in);
        $sort = $in->int('sort_order', false, -9999, 9999, 'Urutan');
        $in->done();
        $sort ??= (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM pos_cash_categories WHERE kind = ?', [$kind]);
        try {
            $id = $this->db->insert(
                'INSERT INTO pos_cash_categories (kind, name, sort_order, created_by) VALUES (?, ?, ?, ?)',
                [$kind, $name, $sort, $this->actor->userId]
            );
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Kategori ' . mb_strtolower(self::KINDS[$kind]) . ' dengan nama ini sudah ada.']) : $e;
        }
        $this->audit->record('cash_category.created', 'cash_category', $id, self::KINDS[$kind] . ' / ' . $name);

        return $this->get($id);
    }

    public function update(int $id, array $data): array
    {
        $this->actor->require('cash.categories', 'Hanya Owner atau Admin yang dapat mengubah kategori kas.');
        $c = $this->find($id);
        $in = new Input($data);
        $name = $in->has('name') ? $this->name($in) : (string) $c['name'];
        $active = $in->has('is_active') ? $in->bool('is_active') : (bool) $c['is_active'];
        $sort = $in->has('sort_order') ? $in->int('sort_order', true, -9999, 9999, 'Urutan') : (int) $c['sort_order'];
        $in->done();
        try {
            $this->db->run('UPDATE pos_cash_categories SET name = ?, is_active = ?, sort_order = ? WHERE id = ?', [$name, $active ? 1 : 0, $sort, $id]);
        } catch (\PDOException $e) {
            throw Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Kategori dengan nama ini sudah ada.']) : $e;
        }
        $changes = [];
        if ($name !== $c['name']) {
            $changes['name'] = ['from' => $c['name'], 'to' => $name];
        }
        if ($active !== (bool) $c['is_active']) {
            $changes['is_active'] = $active;
        }
        $this->audit->record('cash_category.updated', 'cash_category', $id, self::KINDS[$c['kind']] . ' / ' . $name, $changes);

        return $this->get($id);
    }

    /** Deletes an UNUSED category; a used one must be switched off instead. */
    public function delete(int $id): array
    {
        $this->actor->require('cash.categories', 'Hanya Owner atau Admin yang dapat menghapus kategori kas.');
        $c = $this->find($id);
        $used = (int) $this->db->scalar('SELECT COUNT(*) FROM pos_shift_cash_entries WHERE category_id = ?', [$id]);
        if ($used > 0) {
            throw ApiException::conflict("Kategori ini sudah dipakai di $used catatan kas, jadi tidak dapat dihapus agar riwayat tetap utuh. Nonaktifkan saja.", 'category_in_use');
        }
        try {
            $this->db->run('DELETE FROM pos_cash_categories WHERE id = ?', [$id]);
        } catch (\PDOException $e) {
            // A cashier used it a moment ago (foreign key): same answer.
            if (($e->errorInfo[1] ?? null) === 1451) {
                throw ApiException::conflict('Kategori ini baru saja dipakai, jadi tidak dapat dihapus. Nonaktifkan saja.', 'category_in_use');
            }
            throw $e;
        }
        $this->audit->record('cash_category.deleted', 'cash_category', $id, self::KINDS[$c['kind']] . ' / ' . $c['name']);

        return ['deleted' => true];
    }

    /** @return array<string, mixed> */
    private function get(int $id): array
    {
        $r = $this->db->one('SELECT c.*, (SELECT COUNT(*) FROM pos_shift_cash_entries e WHERE e.category_id = c.id) AS used FROM pos_cash_categories c WHERE c.id = ?', [$id]);

        return self::row($r) + ['used' => (int) $r['used']];
    }

    /** @return array<string, mixed> */
    private function find(int $id): array
    {
        return $this->db->one('SELECT * FROM pos_cash_categories WHERE id = ?', [$id]) ?? throw ApiException::notFound('Kategori kas tidak ditemukan.');
    }

    private function name(Input $in): ?string
    {
        $name = $in->str('name', 60, true, 'Nama kategori');

        return $name === null ? null : preg_replace('/\s+/u', ' ', $name);
    }

    /** @param array<string, mixed> $r */
    private static function row(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'kind' => $r['kind'],
            'kind_label' => self::KINDS[$r['kind']] ?? $r['kind'],
            'name' => $r['name'],
            'is_active' => (bool) $r['is_active'],
            'sort_order' => (int) $r['sort_order'],
        ];
    }
}
