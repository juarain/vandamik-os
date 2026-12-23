<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Domain;

use VanDamik\Cashflow\Auth\Actor;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Input;

/**
 * Income and expense categories. Anything already used by the ledger is never deleted — it is switched off instead.
 */
final class Master
{
    private const CATEGORY_KINDS = ['income', 'expense'];

    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
    ) {
    }

    // ================================================================ categories

    public function categories(): array
    {
        $this->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
        $used = [];
        foreach ($this->db->all('SELECT category_id, COUNT(*) AS n FROM cashflow_entries WHERE category_id IS NOT NULL GROUP BY category_id') as $r) {
            $used[(int) $r['category_id']] = (int) $r['n'];
        }

        return array_map(static fn (array $c): array => [
            'id' => (int) $c['id'],
            'kind' => (string) $c['kind'],
            'name' => (string) $c['name'],
            'system' => $c['system_key'] !== null,
            'system_note' => match ($c['system_key']) {
                'pos_sales' => 'Dipakai otomatis untuk penjualan POS',
                'purchase' => 'Dipakai otomatis untuk pembayaran pembelian',
                'food_waste' => 'Dipakai otomatis untuk laporan bahan rusak',
                default => null,
            },
            'active' => (bool) $c['is_active'],
            'used' => $used[(int) $c['id']] ?? 0,
        ], $this->db->all('SELECT * FROM cashflow_categories ORDER BY kind, is_active DESC, sort_order, name'));
    }

    /** @param array<string, mixed> $data */
    public function saveCategory(array $data, ?int $id = null): array
    {
        $this->actor->require('cashflow.master', 'Anda tidak memiliki izin mengelola kategori.');
        $in = new Input($data);
        $name = $in->str('name', 60, true, 'Nama kategori');
        $kind = $id === null ? $in->enum('kind', self::CATEGORY_KINDS, null, 'Jenis kategori') : null;
        $in->done();
        if ($id !== null) {
            $c = $this->db->one('SELECT * FROM cashflow_categories WHERE id = ?', [$id]);
            if ($c === null) {
                throw ApiException::notFound('Kategori tidak ditemukan.');
            }
            $kind = (string) $c['kind'];
        }
        $dup = $this->db->one('SELECT id FROM cashflow_categories WHERE kind = ? AND name = ?' . ($id !== null ? ' AND id <> ?' : ''), $id !== null ? [$kind, $name, $id] : [$kind, $name]);
        if ($dup !== null) {
            throw ApiException::validation(['name' => 'Nama kategori sudah ada.']);
        }
        if ($id === null) {
            $sort = (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM cashflow_categories WHERE kind = ?', [$kind]);
            $id = $this->db->insert(
                'INSERT INTO cashflow_categories (kind, name, sort_order, created_by) VALUES (?, ?, ?, ?)',
                [$kind, $name, min($sort, 32000), $this->actor->userId]
            );
            $this->audit->record('category.created', 'category', $id, $name, ['kind' => $kind]);
        } else {
            $this->db->run('UPDATE cashflow_categories SET name = ? WHERE id = ?', [$name, $id]);
            if ($c['name'] !== $name) {
                $this->audit->record('category.renamed', 'category', $id, $name, ['from' => $c['name'], 'to' => $name]);
            }
        }

        return $this->category($id);
    }

    public function setCategoryActive(int $id, bool $active): array
    {
        $this->actor->require('cashflow.master', 'Anda tidak memiliki izin mengelola kategori.');
        $c = $this->db->one('SELECT * FROM cashflow_categories WHERE id = ?', [$id]);
        if ($c === null) {
            throw ApiException::notFound('Kategori tidak ditemukan.');
        }
        if (!$active && $c['system_key'] !== null) {
            throw ApiException::conflict('Kategori ini dipakai pencatatan otomatis dan tidak dapat dinonaktifkan. Namanya boleh diganti.', 'system_category');
        }
        $this->db->run('UPDATE cashflow_categories SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
        $this->audit->record($active ? 'category.activated' : 'category.deactivated', 'category', $id, (string) $c['name']);

        return $this->category($id);
    }

    public function deleteCategory(int $id): array
    {
        $this->actor->require('cashflow.master', 'Anda tidak memiliki izin mengelola kategori.');
        $c = $this->db->one('SELECT * FROM cashflow_categories WHERE id = ?', [$id]);
        if ($c === null) {
            throw ApiException::notFound('Kategori tidak ditemukan.');
        }
        if ($c['system_key'] !== null) {
            throw ApiException::conflict('Kategori ini dipakai pencatatan otomatis dan tidak dapat dihapus.', 'system_category');
        }
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM cashflow_entries WHERE category_id = ?', [$id]) > 0) {
            throw ApiException::conflict('Kategori ini sudah dipakai transaksi sehingga tidak dapat dihapus. Nonaktifkan saja.', 'category_in_use');
        }
        $this->db->run('DELETE FROM cashflow_categories WHERE id = ?', [$id]);
        $this->audit->record('category.deleted', 'category', $id, (string) $c['name']);

        return ['deleted' => true];
    }

    private function category(int $id): array
    {
        foreach ($this->categories() as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        throw ApiException::notFound('Kategori tidak ditemukan.');
    }
}
