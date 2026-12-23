<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Input;
use VanDamik\Kontrak\Core\Outlet;
use VanDamik\Kontrak\Core\Response;
use VanDamik\Kontrak\Core\Support;
use VanDamik\Kontrak\Core\Upload;

/** Everything a candidate can do with their link: fill in data, add the identity photo, read, sign, download. */
final class Candidate
{
    public const CONSENT = [
        'data' => 'Saya menyatakan data yang saya isi sudah benar.',
        'read' => 'Saya sudah membaca, memahami, dan menyetujui isi kontrak ini.',
    ];

    private const TIDIED = ['full_name' => 'Nama lengkap', 'nick_name' => 'Nama panggilan', 'address_street' => 'Alamat', 'whatsapp' => 'Nomor WhatsApp'];

    private array $contract;

    public function __construct(
        private readonly Db $db,
        private readonly Files $files,
        private readonly Settings $settings,
        private readonly int $contractId,
        private readonly int $linkId,
        private readonly string $ip,
        private readonly string $userAgent,
    ) {
        $this->contract = $db->one('SELECT * FROM ct_contracts WHERE id = ?', [$contractId]) ?? throw ApiException::notFound('Kontrak tidak ditemukan.');
    }

    public function state(): array
    {
        $c = $this->contract;
        $s = json_decode((string) $c['snapshot'], true);
        $k = $this->row();
        $review = $c['status'] === 'data_complete' && $c['data_approved_at'] === null && $this->settings->values()['review_data'] === '1';

        return [
            'status' => (string) $c['status'], 'slug' => (string) $c['slug'],
            'step' => match (true) {
                $c['status'] === 'completed' => 'done',
                $c['status'] === 'waiting_signature' => 'sign',
                $review => 'review',
                $c['status'] === 'data_complete' => 'read',
                default => 'data',
            },
            'company' => $s['company']['company_name'], 'outlet' => $s['outlet']['name'], 'outlet_region' => $s['outlet']['region'], 'position' => (string) $c['position'],
            'type_label' => Templates::TYPES[$c['contract_type']], 'invited_name' => (string) $c['candidate_name'], 'note' => $c['note_to_candidate'],
            'expires_at' => (string) $this->db->scalar('SELECT expires_at FROM ct_links WHERE id = ?', [$this->linkId]),
            'number' => $c['status'] === 'completed' ? $c['number'] : null, 'completed_at' => $c['completed_at'],
            'data' => $k !== null ? self::present($k) : null, 'has_photo' => $k !== null && $k['id_file_id'] !== null,
            'max_mb' => Upload::MAX_BYTES / 1048576, 'consent' => self::CONSENT, 'timezone' => Outlet::timezone((int) $c['outlet_id'])->getName(),
        ];
    }

    /** Tidies the typed data and reports mistakes and suggestions; saves nothing except what was typed originally. */
    public function check(array $data): array
    {
        $this->assertFilling();
        [$values, $suggestions] = $this->clean($data);
        $changes = $this->keepOriginal($data, $values, $suggestions);
        unset($values['nik']);

        return ['values' => $values, 'suggestions' => $suggestions, 'changes' => $changes,
            'readable' => ['birth' => Regions::province($values['birth_province']) . ', ' . Text::date($values['birth_date']), 'address' => self::addressLine($values)]];
    }

    public function submit(array $data): array
    {
        [$v, $suggestions] = $this->clean($data);
        $this->db->transaction(function () use ($v, $data, $suggestions): void {
            $c = Flow::lock($this->db, $this->contractId);
            $this->assertFilling($c);
            $k = $this->row();
            if ($k === null || $k['id_file_id'] === null) {
                throw ApiException::validation(['photo' => $v['id_type'] === 'ktp' ? 'Foto KTP belum diunggah.' : 'Foto kartu pelajar belum diunggah.']);
            }
            $this->keepOriginal($data, $v, $suggestions);
            $nik = $v['nik'] ?? ($v['id_type'] === 'ktp' ? Crypto::open($k['nik_enc']) : null);
            $this->db->run(
                'UPDATE ct_candidates SET full_name = ?, nick_name = ?, birth_province = ?, birth_date = ?, address_street = ?, address_district = ?, address_regency = ?, address_province = ?, whatsapp = ?, id_type = ?,
                 nik_enc = ?, nik_last4 = ?, submitted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE contract_id = ?',
                [$v['full_name'], $v['nick_name'], $v['birth_province'], $v['birth_date'], $v['address_street'], $v['address_district'], $v['address_regency'], $v['address_province'], $v['whatsapp'], $v['id_type'],
                    $nik !== null ? Crypto::seal($nik) : null, $nik !== null ? substr($nik, -4) : null, $this->contractId]
            );
            Flow::move($this->db, $this->audit((string) $v['full_name']), $c, 'data_complete', 'data.submitted', ['data_at' => gmdate('Y-m-d H:i:s'), 'note_to_candidate' => null, 'data_approved_at' => null], ['identity' => $v['id_type']]);
            $this->contract = $c;
        });

        return $this->state();
    }

    /** Before signing, the candidate may still go back and correct something. */
    public function reopen(): array
    {
        $this->db->transaction(function (): void {
            $c = Flow::lock($this->db, $this->contractId);
            Flow::move($this->db, $this->audit(), $c, 'waiting_data', 'data.reopened', ['data_approved_at' => null]);
            $this->contract = $c;
        });

        return $this->state();
    }

    public function photo(?array $file): array
    {
        $this->assertFilling();
        $img = Upload::photo($file);
        $this->db->transaction(function () use ($img): void {
            $c = Flow::lock($this->db, $this->contractId);
            $this->assertFilling($c);
            $this->db->run('INSERT IGNORE INTO ct_candidates (contract_id) VALUES (?)', [$this->contractId]);
            $old = $this->row();
            $id = $this->files->put('identity', $img['bytes'], $img['mime'], $this->contractId, null);
            $this->db->run('UPDATE ct_candidates SET id_file_id = ?, updated_at = UTC_TIMESTAMP() WHERE contract_id = ?', [$id, $this->contractId]);
            if ($old !== null && $old['id_file_id'] !== null) {
                $this->files->erase((int) $old['id_file_id']);
            }
            $this->audit()->contract('identity.uploaded', $c);
        });

        return ['has_photo' => true];
    }

    public function photoFile(): Response
    {
        return $this->files->serve((int) ($this->row()['id_file_id'] ?? 0));
    }

    public function logo(): Response
    {
        $id = json_decode((string) $this->contract['snapshot'], true)['logo_file_id'];

        return $this->settings->logo($id !== null ? (int) $id : 0);
    }

    /** The exact text to be signed. Opening it for the first time makes the contract ready to sign. */
    public function document(): array
    {
        if ($this->contract['status'] === 'data_complete') {
            $this->db->transaction(function (): void {
                $c = Flow::lock($this->db, $this->contractId);
                if ($c['status'] === 'data_complete') {
                    if ($c['data_approved_at'] === null && $this->settings->values()['review_data'] === '1') {
                        throw ApiException::conflict('Data Anda sedang diperiksa. Buka lagi link ini nanti.', 'in_review');
                    }
                    self::offer($this->db, $this->audit(), $c);
                }
                $this->contract = $c;
            });
        }
        if (!in_array($this->contract['status'], ['waiting_signature', 'completed'], true)) {
            throw ApiException::conflict('Lengkapi data Anda terlebih dahulu.', 'data_first');
        }
        $d = $this->latestDocument();

        return ['document' => json_decode((string) Crypto::open((string) $d['body_enc']), true), 'sha256' => (string) $d['sha256'], 'version' => (int) $d['version']];
    }

    public function sign(array $data): array
    {
        $in = new Input($data);
        foreach (array_keys(self::CONSENT) as $k) {
            if (!$in->bool('agree_' . $k)) {
                $in->error('agree_' . $k, 'Centang pernyataan ini untuk melanjutkan.');
            }
        }
        $in->done();
        $drawn = Upload::drawnSignature($data['signature'] ?? null);
        $this->db->transaction(function () use ($data, $drawn): void {
            $c = Flow::lock($this->db, $this->contractId);
            if ($c['status'] === 'completed') {
                $this->contract = $c; // a second tap or a retry after a lost connection

                return;
            }
            if ($c['status'] !== 'waiting_signature') {
                throw ApiException::conflict('Kontrak ini belum siap ditandatangani. Muat ulang halaman.', 'not_ready');
            }
            $d = $this->latestDocument();
            if (!is_string($data['sha256'] ?? null) || !hash_equals((string) $d['sha256'], $data['sha256'])) {
                throw ApiException::conflict('Isi kontrak sudah diperbarui. Baca lagi kontraknya, lalu tanda tangani.', 'document_changed');
            }
            $doc = json_decode((string) Crypto::open((string) $d['body_enc']), true);
            if (!hash_equals((string) $d['sha256'], Document::hash($doc)) || !Document::complete($doc)) {
                throw ApiException::conflict('Naskah kontrak tidak lengkap. Hubungi pihak yang mengirim link ini.', 'document_invalid');
            }
            $name = (string) $this->row()['full_name'];
            $company = $this->settings->signature((int) $c['signature_id']);
            $now = gmdate('Y-m-d H:i:s');
            $sigId = $this->files->put('candidate_signature', $drawn['bytes'], $drawn['mime'], $this->contractId, $name);
            $outlet = (int) $c['outlet_id'];
            $pdf = PdfContract::render($doc, $doc['logo_file_id'] !== null ? $this->files->bytes((int) $doc['logo_file_id']) : Settings::defaultLogo(), [
                'company' => $this->files->bytes((int) $company['file_id']), 'employee' => $drawn['bytes'],
                'proof' => [
                    'Ditandatangani secara elektronik melalui Portal Kontrak ' . $doc['sign']['company']['org'] . '.',
                    'Pihak Pertama: ' . $doc['sign']['company']['name'] . ', tanda tangan perusahaan versi ' . $company['id'] . ', diterbitkan oleh ' . $c['issued_by_name'] . ' pada ' . self::moment((string) $c['issued_at'], $outlet) . '.',
                    'Pihak Kedua: ' . $name . ', ' . self::moment($now, $outlet) . '.',
                    'Naskah versi ' . $d['version'] . ', kode periksa (SHA-256) ' . $d['sha256'] . '.',
                ],
            ]);
            $pdfId = $this->files->put('final_pdf', $pdf, 'application/pdf', $this->contractId, null);
            $this->db->run(
                'INSERT INTO ct_signings (contract_id, document_id, document_sha256, company_signature_id, signature_file_id, link_id, signer_name, consent_text, signed_at, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$this->contractId, $d['id'], $d['sha256'], $company['id'], $sigId, $this->linkId, $name, implode(' ', self::CONSENT), $now, mb_substr($this->ip, 0, 45), mb_substr($this->userAgent, 0, 255)]
            );
            Flow::move($this->db, $this->audit($name), $c, 'completed', 'contract.signed', ['completed_at' => $now, 'final_file_id' => $pdfId, 'final_sha256' => hash('sha256', $pdf)], ['document_version' => (int) $d['version'], 'company_signature' => (int) $company['id']]);
            // The link stays open for a while, only to download the copy.
            $this->db->run('UPDATE ct_links SET expires_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() + (int) $this->settings->values()['download_days'] * 86400), $this->linkId]);
            $this->contract = $c;
        });

        return $this->state();
    }

    public function finalPdf(): Response
    {
        if ($this->contract['status'] !== 'completed') {
            throw ApiException::conflict('Kontrak ini belum selesai ditandatangani.', 'not_finished');
        }
        $this->audit()->contract('contract.downloaded', $this->contract);

        return $this->files->serve((int) $this->contract['final_file_id'], 'Kontrak-' . Text::slug((string) $this->contract['candidate_name']) . '.pdf');
    }

    // ------------------------------------------------------------------ shared with the admin side

    /** Fixes the text to be signed as a new version (only when it differs from the last one) and makes it ready to sign. */
    public static function offer(Db $db, Audit $audit, array &$c): void
    {
        $s = json_decode((string) $c['snapshot'], true);
        $k = $db->one('SELECT * FROM ct_candidates WHERE contract_id = ?', [$c['id']]);
        $doc = Document::build($c, json_decode((string) $c['content'], true), $s['company'], $s['outlet'], self::forDocument($k), $s['logo_file_id']);
        if (!Document::complete($doc)) {
            throw ApiException::conflict('Naskah kontrak belum lengkap. Hubungi pihak yang mengirim link ini.', 'document_invalid');
        }
        $hash = Document::hash($doc);
        $last = $db->one('SELECT version, sha256 FROM ct_documents WHERE contract_id = ? ORDER BY version DESC LIMIT 1', [$c['id']]);
        $version = (int) ($last['version'] ?? 0);
        if ($last === null || $last['sha256'] !== $hash) {
            $version++;
            $db->run('INSERT INTO ct_documents (contract_id, version, body_enc, sha256) VALUES (?, ?, ?, ?)', [$c['id'], $version, Crypto::seal(Templates::json($doc)), $hash]);
        }
        Flow::move($db, $audit, $c, 'waiting_signature', 'document.offered', [], ['document_version' => $version]);
    }

    /** @return array<string, ?string> */
    public static function forDocument(array $k): array
    {
        $nik = Crypto::open($k['nik_enc']);

        return [
            'full_name' => $k['full_name'], 'nick_name' => $k['nick_name'], 'whatsapp' => $k['whatsapp'],
            'birth' => Regions::province($k['birth_province']) . ', ' . Text::date($k['birth_date']), 'address' => self::addressLine($k),
            'identity' => $k['id_type'] === 'ktp' ? 'NIK ' . $nik : 'Kartu pelajar (belum memiliki KTP)',
        ];
    }

    /** For screens: never the full NIK. */
    public static function present(array $k): array
    {
        return [
            'full_name' => $k['full_name'], 'nick_name' => $k['nick_name'], 'birth_province' => $k['birth_province'], 'birth_date' => $k['birth_date'],
            'birth' => $k['birth_date'] !== null ? Regions::province($k['birth_province']) . ', ' . Text::date($k['birth_date']) : null,
            'age' => $k['birth_date'] !== null ? Text::age((string) $k['birth_date'], Support::calendarToday()) : null,
            'address_street' => $k['address_street'], 'address_district' => $k['address_district'], 'address_regency' => $k['address_regency'], 'address_province' => $k['address_province'],
            'address' => $k['address_street'] !== null ? self::addressLine($k) : null, 'whatsapp' => $k['whatsapp'], 'id_type' => $k['id_type'],
            'nik_masked' => $k['nik_last4'] !== null ? '•••• •••• •••• ' . $k['nik_last4'] : null, 'has_photo' => $k['id_file_id'] !== null, 'submitted_at' => $k['submitted_at'],
        ];
    }

    /** What the candidate typed before it was tidied, for the admin. */
    public static function changes(array $k): array
    {
        $o = json_decode((string) Crypto::open($k['original_enc']), true);

        return $o['changes'] ?? [];
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0: array<string, ?string>, 1: list<array<string, mixed>>} */
    private function clean(array $data): array
    {
        $in = new Input($data);
        $v = [
            'full_name' => $in->str('full_name', 120, true, 'Nama lengkap'), 'nick_name' => $in->str('nick_name', 60, true, 'Nama panggilan'),
            'birth_province' => $in->str('birth_province', 2, true, 'Provinsi tempat lahir'), 'birth_date' => null,
            'address_province' => $in->str('address_province', 2, true, 'Provinsi'), 'address_regency' => $in->str('address_regency', 5, true, 'Kabupaten/kota'), 'address_district' => $in->str('address_district', 80, true, 'Kecamatan'),
            'address_street' => $in->str('address_street', 300, true, 'Alamat'), 'whatsapp' => $in->str('whatsapp', 24, true, 'Nomor WhatsApp'),
            'id_type' => $in->enum('id_type', ['ktp', 'student_card'], null, 'Dokumen identitas'), 'nik' => null,
        ];
        $suggest = [];
        foreach (['full_name' => 'Nama lengkap', 'nick_name' => 'Nama panggilan'] as $k => $label) {
            if ($v[$k] === null) {
                continue;
            }
            $n = Normalizer::name($v[$k]);
            $v[$k] = $n['value'];
            if (preg_match("/^[\p{Latin}][\p{Latin}\p{M} .,'’`-]*$/u", $n['value']) !== 1 || mb_strlen($n['value']) < 2) {
                $in->error($k, $label . ' hanya boleh berisi huruf, sesuai identitas.');
            } elseif ($n['suggestion'] !== null) {
                $suggest[] = ['field' => $k, 'label' => $label, 'from' => $n['value'], 'to' => $n['suggestion'], 'why' => 'Tulisan huruf besar dan kecilnya'];
            }
        }
        if ($v['birth_province'] !== null && Regions::province($v['birth_province']) === null) {
            $in->error('birth_province', 'Pilih provinsi dari daftar.');
        }
        $birth = $data['birth_date'] ?? null;
        if (!is_string($birth) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birth, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $in->error('birth_date', 'Pilih tanggal lahir.');
        } else {
            $age = Text::age($birth, Support::calendarToday());
            if ($age < 10 || $age > 90) {
                $in->error('birth_date', 'Periksa lagi tanggal lahirnya, terutama tahunnya.');
            } else {
                $v['birth_date'] = $birth;
            }
        }
        if ($v['address_province'] !== null && Regions::province($v['address_province']) === null) {
            $in->error('address_province', 'Pilih provinsi dari daftar.');
        } elseif ($v['address_regency'] !== null && !Regions::belongs($v['address_regency'], $v['address_province'])) {
            $in->error('address_regency', 'Pilih kabupaten/kota dari daftar.');
        } elseif ($v['address_district'] !== null && ($v['address_district'] = Regions::district($v['address_regency'], $v['address_district'])) === null) {
            $in->error('address_district', 'Pilih kecamatan dari daftar.');
        }
        if ($v['address_street'] !== null) {
            $a = Normalizer::address($v['address_street'], $v['address_province'], $v['address_regency'], $v['address_district']);
            $v['address_street'] = $a['value'];
            if (mb_strlen($a['value']) < 5) {
                $in->error('address_street', 'Tulis alamat lengkap: jalan, nomor, banjar atau desa.');
            }
            foreach ($a['suggestions'] as $s) {
                $suggest[] = ['field' => 'address_street', 'label' => 'Alamat', 'from' => $s['from'], 'to' => $s['to'], 'why' => 'Mungkin maksudnya nama wilayah ini'];
            }
        }
        if ($v['whatsapp'] !== null && ($v['whatsapp'] = Normalizer::whatsapp($v['whatsapp'])) === null) {
            $in->error('whatsapp', 'Nomor WhatsApp tidak valid. Contoh: 0812 3456 7890.');
        }
        $nik = is_string($data['nik'] ?? null) ? (string) preg_replace('/\D/', '', $data['nik']) : '';
        if ($v['id_type'] === 'ktp') {
            if ($nik === '' && ($this->row()['nik_enc'] ?? null) === null) {
                $in->error('nik', 'NIK wajib diisi.');
            } elseif ($nik !== '' && (preg_match('/^[1-9]\d{15}$/', $nik) !== 1 || substr($nik, 12) === '0000')) {
                $in->error('nik', 'NIK harus 16 angka, sesuai KTP.');
            } elseif ($nik !== '') {
                $v['nik'] = $nik;
                $day = (int) substr($nik, 6, 2);
                $coded = sprintf('%02d%02d%02d', $day > 40 ? $day - 40 : $day, (int) substr($nik, 8, 2), (int) substr($nik, 10, 2));
                if ($v['birth_date'] !== null && $coded !== substr($v['birth_date'], 8, 2) . substr($v['birth_date'], 5, 2) . substr($v['birth_date'], 2, 2)) {
                    $suggest[] = ['field' => 'nik', 'label' => 'NIK', 'from' => null, 'to' => null, 'why' => 'Tanggal lahir di dalam NIK berbeda dengan tanggal lahir yang Anda pilih. Periksa lagi keduanya.'];
                }
            }
        }
        $in->done();

        return [$v, $suggest];
    }

    /**
     * Remembers what was typed before it was tidied, and returns the differences.
     * @return list<array{field: string, label: string, from: string, to: string}>
     */
    private function keepOriginal(array $data, array $values, array $suggestions): array
    {
        // The page sends the tidied text back when a suggestion is taken over; what was typed first is still the original.
        $before = json_decode((string) Crypto::open($this->row()['original_enc'] ?? null), true) ?: [];
        $typed = $offered = [];
        foreach (self::TIDIED as $k => $label) {
            $same = in_array((string) $data[$k], $before['offered'][$k] ?? [], true);
            $typed[$k] = $same ? (string) $before['typed'][$k] : mb_substr((string) $data[$k], 0, 400);
            $offered[$k] = array_merge($same ? $before['offered'][$k] : [], [$values[$k]]);
            foreach ($suggestions as $s) {
                if ($s['field'] === $k) {
                    $at = mb_strpos((string) $values[$k], (string) $s['from']);
                    $offered[$k][] = $at === false ? $s['to'] : mb_substr((string) $values[$k], 0, $at) . $s['to'] . mb_substr((string) $values[$k], $at + mb_strlen((string) $s['from']));
                }
            }
            $offered[$k] = array_slice(array_values(array_unique($offered[$k])), -12);
        }
        $changes = self::differences($typed, $values);
        $this->db->run('INSERT INTO ct_candidates (contract_id, original_enc) VALUES (?, ?) ON DUPLICATE KEY UPDATE original_enc = VALUES(original_enc), updated_at = UTC_TIMESTAMP()',
            [$this->contractId, Crypto::seal(Templates::json(['typed' => $typed, 'offered' => $offered, 'changes' => $changes]))]);

        return $changes;
    }

    private static function differences(array $typed, array $clean): array
    {
        $out = [];
        foreach (self::TIDIED as $k => $label) {
            if ($typed[$k] !== $clean[$k]) {
                $out[] = ['field' => $k, 'label' => $label, 'from' => $typed[$k], 'to' => (string) $clean[$k]];
            }
        }

        return $out;
    }

    private static function addressLine(array $k): string
    {
        return $k['address_street'] . ', Kecamatan ' . $k['address_district'] . ', ' . Regions::regency($k['address_regency']) . ', ' . Regions::province($k['address_province']);
    }

    private function row(): ?array
    {
        return $this->db->one('SELECT * FROM ct_candidates WHERE contract_id = ?', [$this->contractId]);
    }

    private function latestDocument(): array
    {
        return $this->db->one('SELECT * FROM ct_documents WHERE contract_id = ? ORDER BY version DESC LIMIT 1', [$this->contractId]) ?? throw ApiException::conflict('Naskah kontrak belum siap.', 'not_ready');
    }

    private function assertFilling(?array $c = null): void
    {
        $status = ($c ?? $this->contract)['status'];
        if ($status !== 'waiting_data') {
            throw ApiException::conflict($status === 'completed' ? 'Kontrak ini sudah selesai ditandatangani.' : 'Data Anda sudah dikirim. Tekan Ubah data bila ada yang salah.', 'data_locked');
        }
    }

    private function audit(?string $name = null): Audit
    {
        return Audit::candidate($this->db, $name ?? (string) $this->contract['candidate_name'], $this->ip, $this->userAgent);
    }

    /** "22 Desember 2026 pukul 14.05 WITA" */
    private static function moment(string $utc, int $outletId): string
    {
        $tz = Outlet::timezone($outletId);
        $d = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($tz);

        return Text::date($d->format('Y-m-d')) . ' pukul ' . $d->format('H.i') . ' ' . (['Asia/Jakarta' => 'WIB', 'Asia/Makassar' => 'WITA', 'Asia/Jayapura' => 'WIT'][$tz->getName()] ?? $d->format('T'));
    }
}
