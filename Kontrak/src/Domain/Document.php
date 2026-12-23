<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

/**
 * Turns the contract text plus the data into the finished document: one plain structure that the web page
 * shows and the PDF prints, so both always say exactly the same.
 */
final class Document
{
    /** Filled in automatically: key => [label, group]. Groups: company, outlet, job, candidate. */
    public const VARIABLES = [
        'nama_perusahaan' => ['Nama perusahaan', 'company'], 'wakil_perusahaan' => ['Nama pemilik/wakil', 'company'], 'jabatan_wakil' => ['Jabatan penandatangan', 'company'],
        'alamat_perusahaan' => ['Alamat perusahaan (alamat cabang)', 'outlet'], 'kontak_perusahaan' => ['Kontak perusahaan', 'company'],
        'nama_cabang' => ['Nama cabang', 'outlet'], 'alamat_cabang' => ['Alamat cabang', 'outlet'], 'wilayah_cabang' => ['Wilayah cabang', 'outlet'], 'penanggung_jawab_cabang' => ['Penanggung jawab cabang', 'outlet'],
        'jam_operasional' => ['Jam operasional', 'outlet'], 'hari_kerja' => ['Hari kerja', 'outlet'], 'jam_masuk' => ['Jam masuk', 'outlet'], 'jam_selesai' => ['Jam selesai', 'outlet'],
        'kota_cabang' => ['Kota cabang (tempat kontrak dibuat)', 'outlet'], 'info_cabang' => ['Informasi lain cabang', 'outlet'],
        'jabatan' => ['Jabatan karyawan', 'job'], 'gaji' => ['Gaji per bulan', 'job'], 'gaji_terbilang' => ['Gaji dalam kata', 'job'], 'tanggal_mulai' => ['Tanggal mulai kerja', 'job'],
        'tanggal_selesai' => ['Tanggal kontrak selesai', 'job'], 'masa_kontrak' => ['Masa kontrak', 'job'], 'ketentuan_tambahan' => ['Ketentuan tambahan', 'job'], 'jenis_kontrak' => ['Jenis kontrak', 'job'],
        'nomor_kontrak' => ['Nomor kontrak', 'job'], 'tanggal_kontrak' => ['Tanggal kontrak', 'job'],
        'nama_karyawan' => ['Nama lengkap karyawan', 'candidate'], 'nama_panggilan' => ['Nama panggilan', 'candidate'], 'tempat_tanggal_lahir' => ['Tempat dan tanggal lahir', 'candidate'],
        'alamat_karyawan' => ['Alamat karyawan', 'candidate'], 'whatsapp_karyawan' => ['Nomor WhatsApp', 'candidate'], 'identitas_karyawan' => ['Nomor identitas', 'candidate'],
    ];

    /** Shown in a preview for what is only known later; an issued document can never contain these. */
    public const BLANK_CANDIDATE = '[diisi calon karyawan]';
    public const BLANK_ISSUE = '[dibuat saat terbit]';
    public const BLANK = '[belum diisi]';
    /** In a preview of a template: what the admin types when making the contract. */
    public const BLANK_JOB = '[diisi saat membuat kontrak]';

    /** @return list<string> the {{names}} in a text */
    public static function used(string $text): array
    {
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/u', $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * @param array<string, mixed> $contract row of ct_contracts
     * @param array<string, ?string> $company Settings::values
     * @param array<string, ?string> $outlet Outlets::snapshot
     * @param array<string, ?string>|null $candidate Candidate::forDocument
     * @return array<string, ?string>
     */
    public static function values(array $contract, array $company, array $outlet, ?array $candidate, array $adminValues): array
    {
        $salary = $contract['salary'] === null ? null : (int) $contract['salary'];
        $months = $contract['duration_months'] !== null ? (int) $contract['duration_months'] : null;
        $issued = $contract['issued_at'] !== null;

        $out = [
            'nama_perusahaan' => $company['company_name'], 'wakil_perusahaan' => $company['representative_name'], 'jabatan_wakil' => $company['representative_position'],
            // A contract saved before 22 Dec 2026 may only have the old company address in its snapshot.
            'alamat_perusahaan' => array_key_exists('address_full', $outlet) ? $outlet['address_full'] : ($company['company_address'] ?? null), 'kontak_perusahaan' => implode(' · ', array_filter([$company['company_phone'], $company['company_email']])) ?: null,
            'nama_cabang' => $outlet['name'], 'alamat_cabang' => $outlet['address'], 'wilayah_cabang' => $outlet['region'], 'penanggung_jawab_cabang' => $outlet['pic_name'],
            'jam_operasional' => $outlet['open_hours'], 'hari_kerja' => $outlet['work_days'], 'jam_masuk' => $outlet['shift_start'], 'jam_selesai' => $outlet['shift_end'],
            'kota_cabang' => array_key_exists('city', $outlet) ? $outlet['city'] : ($company['company_city'] ?? null), 'info_cabang' => $outlet['other_info'],
            'aturan_istirahat' => $outlet['break_rule'] ?? null, // only in contracts saved before it was dropped
            'jabatan' => ($contract['position'] ?? '') !== '' ? (string) $contract['position'] : self::BLANK_JOB,
            'gaji' => $salary === null ? self::BLANK_JOB : Text::rupiah($salary), 'gaji_terbilang' => $salary === null ? self::BLANK_JOB : Text::words($salary),
            'tanggal_mulai' => Text::date($contract['start_date']) ?? self::BLANK_JOB, 'tanggal_selesai' => Text::date($contract['end_date']),
            'masa_kontrak' => $contract['contract_type'] === 'pkwtt' ? 'waktu tidak tertentu' : ($months !== null ? $months . ' (' . Text::words($months) . ') bulan' : self::days($contract)),
            'ketentuan_tambahan' => $contract['extra_terms'], 'jenis_kontrak' => Templates::TYPES[$contract['contract_type']],
            'nomor_kontrak' => $issued ? $contract['number'] : self::BLANK_ISSUE, 'tanggal_kontrak' => $issued ? Text::date($contract['contract_date'], true) : self::BLANK_ISSUE,
            'nama_karyawan' => $candidate['full_name'] ?? null, 'nama_panggilan' => $candidate['nick_name'] ?? null, 'tempat_tanggal_lahir' => $candidate['birth'] ?? null,
            'alamat_karyawan' => $candidate['address'] ?? null, 'whatsapp_karyawan' => $candidate['whatsapp'] ?? null, 'identitas_karyawan' => $candidate['identity'] ?? null,
        ] + array_map(static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null, $adminValues);
        if (($contract['position'] ?? null) === null) {
            // Preview of a template without a contract: every job detail is typed later, when the contract is made.
            foreach (self::VARIABLES as $k => [, $group]) {
                if ($group === 'job' && $out[$k] === null) {
                    $out[$k] = self::BLANK_JOB;
                }
            }
        }

        return $out;
    }

    /**
     * What an admin still has to fill in before this text can be issued.
     * @return list<array{key: string, label: string, where: string}>
     */
    public static function missing(array $content, array $values): array
    {
        $labels = array_column($content['fields'], 'label', 'key');
        $optional = array_column(array_filter($content['fields'], static fn (array $f): bool => !$f['required']), 'key');
        $out = [];
        $check = static function (string $text) use (&$out, $values, $labels, $optional): void {
            foreach (self::used($text) as $k) {
                $group = self::VARIABLES[$k][1] ?? null;
                if ($group === 'candidate' || ($values[$k] ?? null) !== null || in_array($k, $optional, true)) {
                    continue;
                }
                $out[$k] = ['key' => $k, 'label' => $labels[$k] ?? self::VARIABLES[$k][0] ?? '{{' . $k . '}}', 'where' => match ($group) {
                    'company' => 'settings', 'outlet' => 'outlet', 'job' => 'job', default => 'fields',
                }];
            }
        };
        foreach ([$content['title'], $content['intro'], $content['closing']] as $t) {
            $check((string) $t);
        }
        foreach ($content['sections'] as $s) {
            if (!$s['optional']) {
                $check($s['heading'] . "\n" . $s['body']);
            }
        }
        foreach ($content['fields'] as $f) {
            if ($f['required'] && ($values[$f['key']] ?? null) === null) {
                $out[$f['key']] = ['key' => $f['key'], 'label' => $f['label'], 'where' => 'fields'];
            }
        }

        return array_values($out);
    }

    /** @return array<string, mixed> the finished document */
    public static function build(array $contract, array $content, array $company, array $outlet, ?array $candidate, ?int $logoFileId): array
    {
        $values = self::values($contract, $company, $outlet, $candidate, $content['values'] ?? []);
        $optional = array_column(array_filter($content['fields'], static fn (array $f): bool => !$f['required']), 'key');
        $fill = static fn (string $text): string => (string) preg_replace_callback('/\{\{\s*([^{}]*?)\s*\}\}/u', static fn (array $m): string => $values[$m[1]]
            ?? (in_array($m[1], $optional, true) ? '-' : ((self::VARIABLES[$m[1]][1] ?? '') === 'candidate' ? self::BLANK_CANDIDATE : self::BLANK)), $text);
        $sections = [];
        foreach ($content['sections'] as $s) {
            $empty = array_filter(self::used($s['heading'] . "\n" . $s['body']), static fn (string $k): bool => ($values[$k] ?? null) === null && (self::VARIABLES[$k][1] ?? '') !== 'candidate');
            if ($s['optional'] && $empty !== []) {
                continue;
            }
            $sections[] = ['no' => count($sections) + 1, 'heading' => $fill($s['heading']), 'blocks' => self::blocks($fill($s['body']))];
        }
        $cand = static fn (string $k): string => $values[$k] ?? self::BLANK_CANDIDATE;
        $some = static fn (?string $v): string => $v ?? self::BLANK;

        return [
            'v' => 1,
            'title' => $fill($content['title']),
            'number' => $some($values['nomor_kontrak']),
            'logo_file_id' => $logoFileId,
            'parties' => [
                ['label' => 'Pihak Pertama (Perusahaan)', 'rows' => array_values(array_filter([
                    ['Nama perusahaan', $some($values['nama_perusahaan'])], ['Diwakili oleh', $some($values['wakil_perusahaan'])], ['Jabatan', $some($values['jabatan_wakil'])],
                    ['Alamat', $some($values['alamat_perusahaan'])], $values['kontak_perusahaan'] !== null ? ['Kontak', $values['kontak_perusahaan']] : null,
                ]))],
                ['label' => 'Pihak Kedua (Karyawan)', 'rows' => [
                    ['Nama lengkap', $cand('nama_karyawan')], ['Nomor identitas', $cand('identitas_karyawan')], ['Tempat, tanggal lahir', $cand('tempat_tanggal_lahir')],
                    ['Alamat', $cand('alamat_karyawan')], ['WhatsApp', $cand('whatsapp_karyawan')],
                ]],
            ],
            'summary' => [
                ['Jabatan', $values['jabatan']], ['Penempatan', $some($values['nama_cabang'])], ['Jenis kontrak', $values['jenis_kontrak']],
                ['Masa berlaku', $contract['contract_type'] === 'pkwtt' ? 'Mulai ' . $values['tanggal_mulai'] : $values['tanggal_mulai'] . ' sampai ' . $some($values['tanggal_selesai'])],
                ['Gaji per bulan', $values['gaji']],
                ['Jam kerja', $some($values['hari_kerja']) . ', pukul ' . $some($values['jam_masuk']) . ' sampai ' . $some($values['jam_selesai'])],
            ],
            'intro' => self::blocks($fill($content['intro'])),
            'sections' => $sections,
            'closing' => self::blocks($fill($content['closing'])),
            'place_date' => $some($values['kota_cabang']) . ', ' . ($contract['issued_at'] !== null ? Text::date($contract['contract_date']) : self::BLANK_ISSUE),
            'sign' => [
                'company' => ['org' => $some($values['nama_perusahaan']), 'name' => $some($values['wakil_perusahaan']), 'role' => $some($values['jabatan_wakil'])],
                'employee' => ['org' => 'Karyawan', 'name' => $cand('nama_karyawan'), 'role' => $values['jabatan']],
            ],
        ];
    }

    /** True when nothing in the document is still waiting to be filled in. */
    public static function complete(array $doc): bool
    {
        $json = Templates::json($doc);
        foreach (['{{', self::BLANK_CANDIDATE, self::BLANK_ISSUE, self::BLANK, self::BLANK_JOB] as $gap) {
            if (str_contains($json, $gap)) {
                return false;
            }
        }

        return true;
    }

    public static function hash(array $doc): string
    {
        return hash('sha256', Templates::json($doc));
    }

    /** Lines → blocks: "1. text" and "- text" become list items. @return list<array{m: ?string, x: string}> */
    private static function blocks(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = preg_match('/^(\d{1,2}[.)]|[a-z][.)]|[-•])\s+(.+)$/u', $line, $m) === 1 ? ['m' => $m[1] === '-' ? '•' : $m[1], 'x' => $m[2]] : ['m' => null, 'x' => $line];
            }
        }

        return $out;
    }

    private static function days(array $c): ?string
    {
        if ($c['end_date'] === null) {
            return null;
        }
        $n = (int) (new \DateTimeImmutable($c['start_date']))->diff(new \DateTimeImmutable($c['end_date']))->days + 1;

        return $n . ' (' . Text::words($n) . ') hari';
    }
}
