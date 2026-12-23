<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Auth\Actor;
use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Input;
use VanDamik\Kontrak\Core\Response;
use VanDamik\Kontrak\Core\Upload;

/**
 * Company details, the default company signature (kept in versions) and the rules of the process.
 * The address and the city on a contract come from the branch where the employee works (Outlets); the old
 * company_address and company_city settings stay in the table only for contracts that were saved with them.
 */
final class Settings
{
    private const DEFAULTS = [
        'company_name' => 'Warung Van Damik', 'representative_name' => null, 'representative_position' => null,
        'company_address' => null, 'company_city' => null, 'company_phone' => null, 'company_email' => null,
        'logo_file_id' => null, 'number_format' => '{NO}/PK/VD/{BULAN}/{TAHUN}',
        'link_days' => '7', 'review_data' => '0', 'admin_can_issue' => '0', 'purge_days' => '90', 'download_days' => '30',
    ];

    public function __construct(private readonly Db $db, private readonly Files $files, private readonly ?Actor $actor = null, private readonly ?Audit $audit = null)
    {
    }

    /** @return array<string, ?string> */
    public function values(): array
    {
        $out = self::DEFAULTS;
        foreach ($this->db->all('SELECT setting_key, setting_value FROM ct_settings') as $r) {
            if (array_key_exists($r['setting_key'], $out)) {
                $out[$r['setting_key']] = $r['setting_value'];
            }
        }

        return $out;
    }

    /** For the settings page. */
    public function show(): array
    {
        $v = $this->values();
        $sig = $this->signature();

        return [
            'company' => array_intersect_key($v, array_flip(['company_name', 'representative_name', 'representative_position', 'company_phone', 'company_email'])),
            'rules' => [
                'number_format' => $v['number_format'], 'link_days' => (int) $v['link_days'], 'review_data' => $v['review_data'] === '1',
                'admin_can_issue' => $v['admin_can_issue'] === '1', 'purge_days' => (int) $v['purge_days'], 'download_days' => (int) $v['download_days'],
            ],
            'logo' => $v['logo_file_id'] !== null ? 'settings/logo?v=' . $v['logo_file_id'] : null,
            'signature' => $sig !== null ? self::presentSignature($sig) : null,
            'signatures' => array_map([self::class, 'presentSignature'], $this->db->all('SELECT s.*, (SELECT COUNT(*) FROM ct_contracts c WHERE c.signature_id = s.id) AS used FROM ct_signatures s ORDER BY s.id DESC LIMIT 20')),
            'missing' => self::missingCompany($v, $sig !== null),
        ];
    }

    /** @return array<string, mixed>|null the default company signature */
    public function signature(?int $id = null): ?array
    {
        return $id !== null ? $this->db->one('SELECT * FROM ct_signatures WHERE id = ?', [$id]) : $this->db->one('SELECT * FROM ct_signatures WHERE is_default = 1 ORDER BY id DESC LIMIT 1');
    }

    /** @return list<array{key: string, label: string, where: string}> what is still missing before a contract can be issued */
    public static function missingCompany(array $v, bool $hasSignature): array
    {
        $out = [];
        foreach (['company_name' => 'Nama perusahaan', 'representative_name' => 'Nama pemilik/wakil perusahaan', 'representative_position' => 'Jabatan penandatangan'] as $k => $label) {
            if (($v[$k] ?? null) === null || $v[$k] === '') {
                $out[] = ['key' => $k, 'label' => $label, 'where' => 'settings'];
            }
        }
        if (!$hasSignature) {
            $out[] = ['key' => 'signature', 'label' => 'Tanda tangan perusahaan', 'where' => 'settings'];
        }

        return $out;
    }

    public function saveCompany(array $data): array
    {
        $this->actor->require('settings.manage', 'Data perusahaan hanya dapat diubah oleh Owner.');
        $in = new Input($data);
        $new = [
            'company_name' => $in->str('company_name', 120, true, 'Nama perusahaan'),
            'representative_name' => $in->str('representative_name', 120, true, 'Nama pemilik/wakil'),
            'representative_position' => $in->str('representative_position', 120, true, 'Jabatan penandatangan'),
            'company_phone' => $in->str('company_phone', 32, false, 'Nomor telepon'),
            'company_email' => $in->str('company_email', 120, false, 'Email'),
        ];
        if ($new['company_phone'] !== null && preg_match('/^[0-9+() .-]{6,32}$/', $new['company_phone']) !== 1) {
            $in->error('company_phone', 'Nomor telepon tidak valid.');
        }
        if ($new['company_email'] !== null && filter_var($new['company_email'], FILTER_VALIDATE_EMAIL) === false) {
            $in->error('company_email', 'Email tidak valid.');
        }
        foreach ($new as $k => $v) {
            if ($v !== null) {
                $new[$k] = Normalizer::spaces($v);
            }
        }
        $in->done();
        $this->write($new, 'settings.company', 'Data perusahaan');

        return $this->show();
    }

    public function saveRules(array $data): array
    {
        $this->actor->require('settings.manage', 'Aturan hanya dapat diubah oleh Owner.');
        $in = new Input($data);
        $format = $in->str('number_format', 60, true, 'Format nomor kontrak');
        if ($format !== null && (!str_contains($format, '{NO}') || !str_contains($format, '{TAHUN}'))) {
            $in->error('number_format', 'Format harus memuat {NO} dan {TAHUN} supaya nomor tidak kembar.');
        } elseif ($format !== null && preg_match('#^[A-Za-z0-9/._ {}-]+$#', $format) !== 1) {
            $in->error('number_format', 'Hanya boleh huruf, angka, spasi, dan tanda / . - _');
        }
        $new = [
            'number_format' => $format,
            'link_days' => (string) $in->int('link_days', true, 1, 60, 'Masa berlaku link'),
            'purge_days' => (string) $in->int('purge_days', true, 7, 3650, 'Masa simpan'),
            'download_days' => (string) $in->int('download_days', true, 1, 365, 'Masa unduh'),
            'review_data' => $in->bool('review_data') ? '1' : '0',
            'admin_can_issue' => $in->bool('admin_can_issue') ? '1' : '0',
        ];
        $in->done();
        $this->write($new, 'settings.rules', 'Aturan kontrak');

        return $this->show();
    }

    public function saveLogo(?array $file): array
    {
        $this->actor->require('settings.manage', 'Logo hanya dapat diubah oleh Owner.');
        $img = Upload::logo($file);
        $id = $this->files->put('logo', $img['bytes'], $img['mime'], null, $this->actor->name);
        $this->write(['logo_file_id' => (string) $id], 'settings.logo', 'Logo perusahaan');

        return $this->show();
    }

    /** A replaced logo is not erased: contracts that were issued with it keep showing it. */
    public function removeLogo(): array
    {
        $this->actor->require('settings.manage', 'Logo hanya dapat diubah oleh Owner.');
        $this->write(['logo_file_id' => null], 'settings.logo', 'Logo perusahaan');

        return $this->show();
    }

    public function addSignature(?array $file): array
    {
        $this->actor->require('settings.manage', 'Tanda tangan perusahaan hanya dapat diganti oleh Owner.');
        $v = $this->values();
        if ($v['representative_name'] === null || $v['representative_position'] === null) {
            throw ApiException::conflict('Simpan dulu nama dan jabatan penandatangan di Data perusahaan.', 'company_first');
        }
        $img = Upload::signatureFile($file);
        $this->db->transaction(function () use ($img, $v): void {
            $fileId = $this->files->put('company_signature', $img['bytes'], $img['mime'], null, $this->actor->name);
            $this->db->run('UPDATE ct_signatures SET is_default = 0 WHERE is_default = 1');
            $id = $this->db->insert(
                'INSERT INTO ct_signatures (file_id, signer_name, signer_position, is_default, uploaded_by, uploaded_by_name) VALUES (?, ?, ?, 1, ?, ?)',
                [$fileId, $v['representative_name'], $v['representative_position'], $this->actor->userId, $this->actor->name]
            );
            $this->audit->record('signature.added', 'signature', $id, 'Versi ' . $id);
        });

        return $this->show();
    }

    /** Uses an earlier version as default again. */
    public function chooseSignature(int $id): array
    {
        $this->actor->require('settings.manage', 'Tanda tangan perusahaan hanya dapat diganti oleh Owner.');
        if ($this->signature($id) === null) {
            throw ApiException::notFound('Versi tanda tangan tidak ditemukan.');
        }
        $this->db->transaction(function () use ($id): void {
            $this->db->run('UPDATE ct_signatures SET is_default = IF(id = ?, 1, 0)', [$id]);
            $this->audit->record('signature.chosen', 'signature', $id, 'Versi ' . $id);
        });

        return $this->show();
    }

    public function logo(?int $fileId = null): Response
    {
        $id = $fileId ?? (int) ($this->values()['logo_file_id'] ?? 0);

        return $id > 0 ? $this->files->serve($id)->withHeaders(['Cache-Control' => 'private, max-age=86400']) : Response::file(self::defaultLogo(), 'image/png');
    }

    public static function defaultLogo(): string
    {
        return (string) file_get_contents(CT_ROOT . '/database/logo.png');
    }

    public function signatureImage(int $id): Response
    {
        $this->actor->require('contracts.manage', 'Anda tidak memiliki izin.');
        $s = $this->signature($id) ?? throw ApiException::notFound('Versi tanda tangan tidak ditemukan.');

        return $this->files->serve((int) $s['file_id'])->withHeaders(['Cache-Control' => 'private, max-age=86400']);
    }

    // ------------------------------------------------------------------ internals

    /** @param array<string, ?string> $new */
    private function write(array $new, string $action, string $label): void
    {
        $old = $this->values();
        $changed = array_filter($new, static fn (?string $v, string $k): bool => $v !== $old[$k], ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        $this->db->transaction(function () use ($changed, $old, $action, $label): void {
            foreach ($changed as $k => $v) {
                $this->db->run('INSERT INTO ct_settings (setting_key, setting_value, updated_by_name, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_name = VALUES(updated_by_name), updated_at = VALUES(updated_at)', [$k, $v, $this->actor->name]);
            }
            $this->audit->record($action, 'settings', null, $label, array_map(static fn (string $k): array => ['field' => $k, 'from' => $old[$k], 'to' => $changed[$k]], array_keys($changed)));
        });
    }

    private static function presentSignature(array $s): array
    {
        return ['id' => (int) $s['id'], 'url' => 'signatures/' . $s['id'], 'signer_name' => (string) $s['signer_name'], 'signer_position' => (string) $s['signer_position'],
            'is_default' => (bool) $s['is_default'], 'uploaded_by' => $s['uploaded_by_name'], 'created_at' => (string) $s['created_at'], 'used' => isset($s['used']) ? (int) $s['used'] : null];
    }
}
