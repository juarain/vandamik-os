<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Auth\Actor;
use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Input;

/**
 * Contract templates. The text holds {{names}} that are filled in automatically (Document::VARIABLES) or
 * by the admin per contract (the template's own fields). Every save makes a new version; contracts keep
 * their own copy of the text, so changing a template never touches a contract that already exists.
 */
final class Templates
{
    public const TYPES = ['pkwt' => 'Perjanjian Kerja Waktu Tertentu (PKWT)', 'pkwtt' => 'Perjanjian Kerja Waktu Tidak Tertentu (PKWTT)'];

    public function __construct(private readonly Db $db, private readonly Actor $actor, private readonly Audit $audit)
    {
    }

    /** Puts the two starting templates in an empty database: a neutral start for the Owner to read and edit. */
    public static function seed(Db $db): void
    {
        foreach (json_decode((string) file_get_contents(CT_ROOT . '/database/templates.json'), true) ?: [] as $t) {
            if ($db->scalar('SELECT id FROM ct_templates WHERE builtin_key = ?', [$t['key']]) !== null) {
                continue;
            }
            $content = self::contentOf($t);
            $db->transaction(static function () use ($db, $t, $content): void {
                $db->run(
                    "INSERT IGNORE INTO ct_templates (builtin_key, name, contract_type, title, intro, closing, sections, fields, version, updated_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'Sistem')",
                    [$t['key'], $t['name'], $t['contract_type'], $content['title'], $content['intro'], $content['closing'], self::json($content['sections']), self::json($content['fields'])]
                );
                $id = (int) $db->scalar('SELECT id FROM ct_templates WHERE builtin_key = ?', [$t['key']]);
                $db->run("INSERT IGNORE INTO ct_template_versions (template_id, version, content, saved_by_name) VALUES (?, 1, ?, 'Sistem')", [$id, self::json($content)]);
            });
        }
    }

    /**
     * ct_2026_12_22_002: the article "Pengunduran Diri" (tell one month ahead, otherwise half of the
     * unpaid salary). A starting template nobody edited takes over the whole new text; one the Owner
     * edited only gets the article added. Always as a new version, so the old text stays readable.
     * Contracts keep their own copy and are not touched.
     */
    public static function addResignation(Db $db): void
    {
        foreach (json_decode((string) file_get_contents(CT_ROOT . '/database/templates.json'), true) ?: [] as $t) {
            $db->transaction(static function () use ($db, $t): void {
                $old = $db->one('SELECT * FROM ct_templates WHERE builtin_key = ? FOR UPDATE', [$t['key']]);
                if ($old === null) {
                    return;
                }
                $content = self::contentOf(['sections' => json_decode((string) $old['sections'], true) ?: [], 'fields' => json_decode((string) $old['fields'], true) ?: []] + $old);
                $has = static fn (array $list, string $word): array => array_keys(array_filter($list, static fn (array $s): bool => mb_stripos((string) $s['heading'], $word) !== false));
                if ($has($content['sections'], 'pengunduran diri') !== []) {
                    return;
                }
                if ((int) $old['version'] === 1 && $old['updated_by_name'] === 'Sistem') {
                    $content = self::contentOf($t);
                } else {
                    $new = $t['sections'][$has($t['sections'], 'pengunduran diri')[0]];
                    $at = $has($content['sections'], 'berakhir')[0] ?? count($content['sections']);
                    array_splice($content['sections'], $at, 0, [$new]);
                }
                $version = (int) $old['version'] + 1;
                $db->run("UPDATE ct_templates SET title = ?, intro = ?, closing = ?, sections = ?, fields = ?, version = ?, updated_by_name = 'Sistem', updated_at = UTC_TIMESTAMP() WHERE id = ?",
                    [$content['title'], $content['intro'], $content['closing'], self::json($content['sections']), self::json($content['fields']), $version, (int) $old['id']]);
                $db->run("INSERT INTO ct_template_versions (template_id, version, content, saved_by_name) VALUES (?, ?, ?, 'Sistem')", [(int) $old['id'], $version, self::json($content)]);
            });
        }
    }

    /**
     * ct_2026_12_22_003: the break rule is no longer part of a branch nor of a contract. Every template that
     * prints {{aturan_istirahat}} loses that line (and the line that points to it), as a new version, so
     * the old text stays readable. Drafts that were not issued yet are cleaned the same way; issued
     * contracts keep their own copy and are not touched.
     */
    public static function dropBreakRule(Db $db): void
    {
        foreach ($db->all('SELECT id FROM ct_templates') as $row) {
            $db->transaction(static function () use ($db, $row): void {
                $old = $db->one('SELECT * FROM ct_templates WHERE id = ? FOR UPDATE', [$row['id']]);
                $content = self::contentOf(['sections' => json_decode((string) $old['sections'], true) ?: [], 'fields' => json_decode((string) $old['fields'], true) ?: []] + $old);
                $new = self::withoutBreakRule($content);
                if ($new === $content) {
                    return;
                }
                $version = (int) $old['version'] + 1;
                $db->run("UPDATE ct_templates SET sections = ?, version = ?, updated_by_name = 'Sistem', updated_at = UTC_TIMESTAMP() WHERE id = ?", [self::json($new['sections']), $version, (int) $old['id']]);
                $db->run("INSERT INTO ct_template_versions (template_id, version, content, saved_by_name) VALUES (?, ?, ?, 'Sistem')", [(int) $old['id'], $version, self::json($new)]);
            });
        }
        foreach ($db->all("SELECT id, content FROM ct_contracts WHERE status = 'draft' AND snapshot IS NULL") as $c) {
            $content = json_decode((string) $c['content'], true);
            if (!is_array($content) || !isset($content['sections'])) {
                continue;
            }
            $new = self::withoutBreakRule($content);
            if ($new !== $content) {
                $db->run("UPDATE ct_contracts SET content = ? WHERE id = ? AND status = 'draft'", [self::json($new), (int) $c['id']]);
            }
        }
    }

    /** @param array<string, mixed> $content @return array<string, mixed> */
    public static function withoutBreakRule(array $content): array
    {
        foreach ($content['sections'] as $i => $sec) {
            $lines = explode("\n", (string) $sec['body']);
            $keep = array_values(array_filter($lines, static fn (string $l): bool => !str_contains($l, '{{aturan_istirahat}}')
                && preg_match('/^\s*(\d{1,2}[.)]\s+)?Mendapat waktu istirahat sesuai pasal Waktu Kerja\.?\s*$/u', $l) !== 1));
            if (count($keep) === count($lines)) {
                continue;
            }
            $n = 0;
            $keep = array_map(static function (string $l) use (&$n): string {
                return preg_match('/^(\d{1,2})([.)])\s+(.*)$/u', $l, $m) === 1 ? (++$n) . $m[2] . ' ' . $m[3] : $l;
            }, $keep);
            $body = trim(implode("\n", $keep));
            if ($body === '') {
                unset($content['sections'][$i]); // a section that only held the break rule goes
                continue;
            }
            $content['sections'][$i]['body'] = $body;
        }
        $content['sections'] = array_values($content['sections']);

        return $content;
    }

    public function list(): array
    {
        return array_map(fn (array $t): array => [
            'id' => (int) $t['id'], 'name' => (string) $t['name'], 'contract_type' => (string) $t['contract_type'], 'type_label' => self::TYPES[$t['contract_type']],
            'version' => (int) $t['version'], 'is_active' => (bool) $t['is_active'], 'sections' => count(json_decode((string) $t['sections'], true) ?: []),
            'updated_by' => $t['updated_by_name'], 'updated_at' => (string) $t['updated_at'],
        ], $this->db->all('SELECT * FROM ct_templates ORDER BY is_active DESC, contract_type, name'));
    }

    public function get(int $id): array
    {
        $t = $this->row($id);

        return [
            'id' => (int) $t['id'], 'name' => (string) $t['name'], 'contract_type' => (string) $t['contract_type'], 'version' => (int) $t['version'], 'is_active' => (bool) $t['is_active'],
            'content' => self::contentOf(['sections' => json_decode((string) $t['sections'], true), 'fields' => json_decode((string) $t['fields'], true)] + $t),
            'versions' => array_map(static fn (array $v): array => ['version' => (int) $v['version'], 'by' => $v['saved_by_name'], 'at' => (string) $v['created_at']],
                $this->db->all('SELECT version, saved_by_name, created_at FROM ct_template_versions WHERE template_id = ? ORDER BY version DESC LIMIT 30', [$id])),
        ];
    }

    public function version(int $id, int $version): array
    {
        $this->row($id);
        $json = $this->db->scalar('SELECT content FROM ct_template_versions WHERE template_id = ? AND version = ?', [$id, $version]);
        if ($json === null) {
            throw ApiException::notFound('Versi template tidak ditemukan.');
        }

        return ['version' => $version, 'content' => json_decode((string) $json, true)];
    }

    public function save(array $data, ?int $id = null): array
    {
        $this->actor->require('settings.manage', 'Template hanya dapat diubah oleh Owner.');
        $in = new Input($data);
        $name = $in->str('name', 120, true, 'Nama template');
        $type = $in->enum('contract_type', array_keys(self::TYPES), null, 'Jenis kontrak');
        $content = self::validate(is_array($data['content'] ?? null) ? $data['content'] : [], $in);
        $in->done();
        $id = $this->db->transaction(function () use ($id, $name, $type, $content, $data): int {
            $values = [$name, $type, $content['title'], $content['intro'], $content['closing'], self::json($content['sections']), self::json($content['fields'])];
            if ($id !== null) {
                $old = $this->db->one('SELECT * FROM ct_templates WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('Template tidak ditemukan.');
                if (isset($data['version']) && (int) $data['version'] !== (int) $old['version']) {
                    throw ApiException::conflict('Template ini baru saja diubah orang lain. Muat ulang halaman supaya perubahannya tidak tertimpa.', 'template_changed');
                }
                $version = (int) $old['version'] + 1;
                $this->db->run('UPDATE ct_templates SET name = ?, contract_type = ?, title = ?, intro = ?, closing = ?, sections = ?, fields = ?, version = ?, updated_by_name = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                    [...$values, $version, $this->actor->name, $id]);
            } else {
                $version = 1;
                $id = $this->db->insert('INSERT INTO ct_templates (name, contract_type, title, intro, closing, sections, fields, version, updated_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)', [...$values, $this->actor->name]);
            }
            $this->db->run('INSERT INTO ct_template_versions (template_id, version, content, saved_by_name) VALUES (?, ?, ?, ?)', [$id, $version, self::json($content), $this->actor->name]);
            $this->audit->record($version === 1 ? 'template.created' : 'template.updated', 'template', $id, $name, ['version' => $version]);

            return $id;
        });

        return $this->get($id);
    }

    public function setActive(int $id, bool $active): array
    {
        $this->actor->require('settings.manage', 'Template hanya dapat diubah oleh Owner.');
        $t = $this->row($id);
        if (!$active && (int) $this->db->scalar('SELECT COUNT(*) FROM ct_templates WHERE is_active = 1 AND id <> ?', [$id]) === 0) {
            throw ApiException::conflict('Harus ada minimal satu template yang aktif.', 'last_template');
        }
        $this->db->run('UPDATE ct_templates SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
        $this->audit->record($active ? 'template.activated' : 'template.deactivated', 'template', $id, (string) $t['name']);

        return $this->get($id);
    }

    /**
     * Checks contract text, from a template or from one contract.
     * @return array{title: ?string, intro: ?string, closing: ?string, sections: list<array{heading: string, body: string, optional: bool}>, fields: list<array{key: string, label: string, hint: ?string, required: bool}>}
     */
    public static function validate(array $c, Input $in): array
    {
        $text = static function (mixed $v, int $max): ?string {
            if (!is_string($v)) {
                return '';
            }
            $v = trim((string) preg_replace(['/\r\n?/', '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '/[ \t]+\n/', '/\n{3,}/'], ["\n", '', "\n", "\n\n"], $v));

            return mb_strlen($v) > $max ? null : $v;
        };
        $out = ['title' => $text($c['title'] ?? null, 160), 'intro' => $text($c['intro'] ?? null, 3000), 'closing' => $text($c['closing'] ?? null, 3000), 'sections' => [], 'fields' => []];
        if ($out['title'] === null || $out['title'] === '') {
            $in->error('title', 'Judul kontrak wajib diisi (paling panjang 160 huruf).');
        }
        foreach (['intro' => 'Pembuka', 'closing' => 'Penutup'] as $k => $label) {
            if ($out[$k] === null) {
                $in->error($k, $label . ' paling panjang 3.000 huruf.');
            }
        }
        $keys = [];
        $fields = is_array($c['fields'] ?? null) ? array_values($c['fields']) : [];
        if (count($fields) > 20) {
            $in->error('fields', 'Paling banyak 20 isian.');
        }
        foreach ($fields as $i => $f) {
            $label = $text(is_array($f) ? ($f['label'] ?? null) : null, 80);
            if ($label === null || $label === '') {
                $in->error("fields.$i", 'Nama isian wajib diisi (paling panjang 80 huruf).');
                continue;
            }
            $key = is_string($f['key'] ?? null) && preg_match('/^[a-z][a-z0-9_]{0,40}$/', $f['key']) === 1 ? $f['key'] : str_replace('-', '_', Text::slug($label, 40));
            if ($key === '' || isset(Document::VARIABLES[$key]) || in_array($key, $keys, true)) {
                $in->error("fields.$i", 'Nama isian ini sudah dipakai. Pakai nama lain.');
                continue;
            }
            $keys[] = $key;
            $out['fields'][] = ['key' => $key, 'label' => $label, 'hint' => $text($f['hint'] ?? null, 160) ?: null, 'required' => ($f['required'] ?? true) !== false];
        }
        $known = array_merge(array_keys(Document::VARIABLES), $keys);
        $unknown = static fn (string $s): ?string => ($u = array_diff(Document::used($s), $known)) !== [] ? 'Isian tidak dikenal: {{' . implode('}}, {{', $u) . '}}. Pilih dari tombol Sisipkan data.' : null;
        $sections = is_array($c['sections'] ?? null) ? array_values($c['sections']) : [];
        if ($sections === [] || count($sections) > 60) {
            $in->error('sections', $sections === [] ? 'Kontrak harus punya minimal satu pasal.' : 'Paling banyak 60 pasal.');
        }
        foreach ($sections as $i => $s) {
            $heading = $text(is_array($s) ? ($s['heading'] ?? null) : null, 160);
            $body = $text(is_array($s) ? ($s['body'] ?? null) : null, 12000);
            if ($heading === null || $heading === '') {
                $in->error("sections.$i.heading", 'Judul pasal wajib diisi.');
            }
            if ($body === null || $body === '') {
                $in->error("sections.$i.body", $body === null ? 'Isi pasal terlalu panjang.' : 'Isi pasal wajib diisi, atau hapus pasalnya.');
            }
            if (($u = $unknown($heading . "\n" . $body)) !== null) {
                $in->error("sections.$i.body", $u);
            }
            $out['sections'][] = ['heading' => (string) $heading, 'body' => (string) $body, 'optional' => ($s['optional'] ?? false) === true];
        }
        foreach (['title', 'intro', 'closing'] as $k) {
            if (($u = $unknown((string) $out[$k])) !== null) {
                $in->error($k, $u);
            }
        }

        return $out;
    }

    public function row(int $id): array
    {
        return $this->db->one('SELECT * FROM ct_templates WHERE id = ?', [$id]) ?? throw ApiException::notFound('Template tidak ditemukan.');
    }

    public static function contentOf(array $t): array
    {
        return ['title' => (string) $t['title'], 'intro' => (string) ($t['intro'] ?? ''), 'closing' => (string) ($t['closing'] ?? ''), 'sections' => $t['sections'] ?? [], 'fields' => $t['fields'] ?? []];
    }

    public static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
