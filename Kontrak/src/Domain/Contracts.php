<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Auth\Actor;
use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Input;
use VanDamik\Kontrak\Core\Outlet;
use VanDamik\Kontrak\Core\Response;
use VanDamik\Kontrak\Core\Support;

/** The admin side of a contract: draft, preview, issue, link, cancel, revise, and the finished PDF. */
final class Contracts
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly Files $files,
        private readonly Settings $settings,
        private readonly Outlets $outlets,
        private readonly Links $links,
    ) {
    }

    // ------------------------------------------------------------------ reading

    /** @param array<string, mixed> $f */
    public function list(array $f, int $limit, int $offset, int $page): array
    {
        $this->reader();
        Maintenance::expire($this->db);
        [$where, $params] = $this->filter($f);
        $status = $f['status'] ?? null;
        $statusSql = $status !== null && isset(Flow::LABELS[$status]) ? ' AND c.status = ?' : '';
        $rows = $this->db->all("SELECT c.*, k.full_name FROM ct_contracts c LEFT JOIN ct_candidates k ON k.contract_id = c.id WHERE $where$statusSql ORDER BY c.id DESC LIMIT $limit OFFSET $offset",
            $statusSql !== '' ? [...$params, $status] : $params);

        return [
            'items' => array_map(fn (array $c): array => $this->row($c), $rows),
            'total' => (int) $this->db->scalar("SELECT COUNT(*) FROM ct_contracts c LEFT JOIN ct_candidates k ON k.contract_id = c.id WHERE $where$statusSql", $statusSql !== '' ? [...$params, $status] : $params),
            'page' => $page, 'per_page' => $limit,
        ];
    }

    public function dashboard(): array
    {
        $this->reader();
        Maintenance::expire($this->db);
        [$where, $params] = $this->filter([]);
        $counts = array_fill_keys(array_keys(Flow::LABELS), 0);
        foreach ($this->db->all("SELECT c.status, COUNT(*) AS n FROM ct_contracts c WHERE $where GROUP BY c.status", $params) as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $v = $this->settings->values();
        $outlets = $this->outlets->list();

        return [
            'total' => array_sum($counts), 'counts' => $counts,
            'latest' => $this->list([], 6, 0, 1)['items'],
            'setup' => [
                'company' => Settings::missingCompany($v, $this->settings->signature() !== null),
                'outlets' => array_values(array_map(static fn (array $o): array => ['id' => $o['id'], 'name' => $o['name'], 'missing' => count($o['missing'])], array_filter($outlets, static fn (array $o): bool => $o['active'] && $o['missing'] !== []))),
            ],
        ];
    }

    public function get(int $id): array
    {
        $c = $this->find($id);
        $content = json_decode((string) $c['content'], true);
        $cand = $this->db->one('SELECT * FROM ct_candidates WHERE contract_id = ?', [$id]);
        $sign = $this->db->one('SELECT * FROM ct_signings WHERE contract_id = ?', [$id]);
        $doc = $this->db->one('SELECT version, sha256, created_at FROM ct_documents WHERE contract_id = ? ORDER BY version DESC LIMIT 1', [$id]);
        $revisions = $this->db->all('SELECT id, number, status, revision_no FROM ct_contracts WHERE revision_of = ? ORDER BY id', [$id]);
        $origin = $c['revision_of'] !== null ? $this->db->one('SELECT id, number FROM ct_contracts WHERE id = ?', [$c['revision_of']]) : null;
        $outlet = $c['snapshot'] !== null ? json_decode((string) $c['snapshot'], true)['outlet'] : null;

        return $this->row($c) + [
            'template_id' => $c['template_id'] !== null ? (int) $c['template_id'] : null, 'template_version' => $c['template_version'] !== null ? (int) $c['template_version'] : null,
            'candidate_phone' => $c['candidate_phone'], 'duration_months' => $c['duration_months'] !== null ? (int) $c['duration_months'] : null, 'extra_terms' => $c['extra_terms'],
            'content' => $content, 'salary_text' => Text::rupiah((int) $c['salary']),
            'outlet_snapshot' => $outlet, 'missing' => $c['status'] === 'draft' ? $this->missing($c, $content) : [],
            'issued_at' => $c['issued_at'], 'issued_by' => $c['issued_by_name'], 'data_at' => $c['data_at'], 'completed_at' => $c['completed_at'],
            'cancelled_at' => $c['cancelled_at'], 'cancel_reason' => $c['cancel_reason'], 'purged_at' => $c['purged_at'], 'note_to_candidate' => $c['note_to_candidate'],
            'needs_review' => $c['status'] === 'data_complete' && $c['data_approved_at'] === null && $this->settings->values()['review_data'] === '1',
            'link' => $c['status'] === 'draft' ? null : $this->links->present($c, $this->actor->can('contracts.issue')),
            'candidate' => $cand !== null && $cand['submitted_at'] !== null ? Candidate::present($cand) + ['changes' => Candidate::changes($cand)] : null,
            'document' => $doc !== null ? ['version' => (int) $doc['version'], 'sha256' => $doc['sha256'], 'created_at' => $doc['created_at']] : null,
            'signing' => $sign !== null ? [
                'signed_at' => $sign['signed_at'], 'signer_name' => $sign['signer_name'], 'ip' => $sign['ip_address'], 'user_agent' => $sign['user_agent'],
                'document_sha256' => $sign['document_sha256'], 'consent' => $sign['consent_text'], 'company_signature' => (int) $sign['company_signature_id'],
            ] : null,
            'final_sha256' => $c['final_sha256'],
            'revision_of' => $origin !== null ? ['id' => (int) $origin['id'], 'number' => $origin['number']] : null,
            'revisions' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'number' => $r['number'], 'status' => $r['status'], 'status_label' => Flow::LABELS[$r['status']]], $revisions),
        ];
    }

    /** The document as it is now: the real one once offered to the candidate, otherwise built from the draft. */
    public function preview(int $id): array
    {
        $c = $this->find($id);

        return ['document' => $this->document($c), 'missing' => $c['status'] === 'draft' ? $this->missing($c, json_decode((string) $c['content'], true)) : [], 'final' => $c['status'] === 'completed'];
    }

    /**
     * "Lihat Preview": contract text (a template, also one not saved yet, or a draft) shown as the finished
     * document for one branch. Read only: nothing is saved, no link or invitation is made, no status changes.
     * Without an employee the employee's data stay placeholders; with a draft its job data are used.
     *
     * @return array<string, mixed>
     */
    public function previewText(array $data): array
    {
        $this->reader();
        $in = new Input($data);
        $draftId = $in->int('contract_id', false, 1, 2147483647, 'Kontrak');
        $templateId = $in->int('template_id', false, 1, 2147483647, 'Template');
        $draft = $draftId !== null ? $this->find($draftId) : null;
        $type = $draft['contract_type'] ?? $in->enum('contract_type', array_keys(Templates::TYPES), 'pkwt', 'Jenis kontrak');
        $content = null;
        if (is_array($data['content'] ?? null)) {
            $content = Templates::validate($data['content'], $in);
        } elseif ($templateId !== null) {
            $t = $this->db->one('SELECT * FROM ct_templates WHERE id = ?', [$templateId]) ?? throw ApiException::notFound('Template tidak ditemukan.');
            $content = Templates::contentOf(['sections' => json_decode((string) $t['sections'], true), 'fields' => json_decode((string) $t['fields'], true)] + $t);
            $type = (string) $t['contract_type'];
        } elseif ($draft === null) {
            $in->error('content', 'Tidak ada isi kontrak untuk ditampilkan.');
        }
        $in->done();
        $outlets = array_values(array_filter($this->outlets->list(), static fn (array $o): bool => $o['active']));
        // Without a choice: the draft's branch, else the first branch whose data are complete, else the first one.
        $complete = array_values(array_filter($outlets, static fn (array $o): bool => $o['missing'] === []));
        $outletId = (int) ($data['outlet_id'] ?? 0) ?: (int) ($draft['outlet_id'] ?? ($complete[0]['id'] ?? $outlets[0]['id'] ?? 0));
        $outlet = $this->outlets->get($outletId);
        $v = $this->settings->values();
        if ($draft !== null && $content === null) {
            $doc = $this->document($draft); // the contract as it is now, exactly what the detail page shows
            $content = json_decode((string) $draft['content'], true);
            $c = $draft;
        } else {
            $c = $draft !== null ? ['content' => null] + $draft : [
                'contract_type' => $type, 'position' => null, 'salary' => null, 'start_date' => null, 'end_date' => null, 'duration_months' => null,
                'extra_terms' => null, 'number' => null, 'contract_date' => null, 'issued_at' => null,
            ];
            $c['contract_type'] = $type;
            // Without a draft, what the admin types per contract is shown as such, not as missing.
            $content['values'] = $draft !== null ? (json_decode((string) $draft['content'], true)['values'] ?? [])
                : array_fill_keys(array_column($content['fields'], 'key'), Document::BLANK_JOB);
            $doc = Document::build($c, $content, $v, Outlets::snapshot($outlet), null, $v['logo_file_id'] !== null ? (int) $v['logo_file_id'] : null);
        }
        $missing = array_merge(Settings::missingCompany($v, $this->settings->signature() !== null), $outlet['missing'],
            Document::missing($content, Document::values($c, $v, Outlets::snapshot($outlet), null, $content['values'] ?? [])));
        $seen = [];
        $missing = array_values(array_filter($missing, static function (array $m) use (&$seen): bool {
            if (isset($seen[$m['label']]) || in_array($m['key'], ['nama_karyawan'], true)) {
                return false;
            }
            $seen[$m['label']] = true;

            return true;
        }));
        $drafts = $this->db->all("SELECT id, candidate_name, position, outlet_id FROM ct_contracts WHERE status = 'draft' AND contract_type = ? ORDER BY id DESC LIMIT 30", [$type]);

        return [
            'document' => $doc,
            'missing' => $missing,
            'type' => $type, 'type_label' => Templates::TYPES[$type],
            'outlet' => ['id' => $outlet['id'], 'name' => $outlet['name']],
            'outlets' => array_map(static fn (array $o): array => ['id' => $o['id'], 'name' => $o['name']], $outlets),
            'draft' => $draft !== null ? ['id' => (int) $draft['id'], 'name' => $draft['candidate_name'], 'status' => $draft['status']] : null,
            'drafts' => array_values(array_map(static fn (array $d): array => ['id' => (int) $d['id'], 'label' => trim($d['candidate_name'] . ' · ' . $d['position'], ' ·')],
                array_filter($drafts, static fn (array $d): bool => Outlet::permits((int) $d['outlet_id'])))),
        ];
    }

    /** The same preview as a PDF, always marked as a draft and never signed. */
    public function previewPdf(array $data): Response
    {
        $doc = $this->previewText($data)['document'];

        return Response::file(PdfContract::render($doc, $this->logo($doc), null), 'application/pdf', 'Preview-kontrak.pdf');
    }

    public function pdf(int $id): Response
    {
        $c = $this->find($id);
        $name = 'Kontrak-' . Text::slug((string) $c['candidate_name']);
        if ($c['status'] === 'completed') {
            $this->audit->contract('contract.downloaded', $c);

            return $this->files->serve((int) $c['final_file_id'], $name . '-' . Text::slug((string) $c['number']) . '.pdf');
        }
        $doc = $this->document($c);

        return Response::file(PdfContract::render($doc, $this->logo($doc), null), 'application/pdf', $name . '-draf.pdf');
    }

    public function identityPhoto(int $id): Response
    {
        $c = $this->find($id);
        $file = $this->db->scalar('SELECT id_file_id FROM ct_candidates WHERE contract_id = ?', [$id]);
        if ($file === null) {
            throw ApiException::notFound('Foto identitas tidak ada.', 'file_missing');
        }
        $this->audit->contract('identity.viewed', $c);

        return $this->files->serve((int) $file);
    }

    /** The full NIK, only on request and always written in the history. */
    public function identityNumber(int $id): array
    {
        $c = $this->find($id);
        $nik = Crypto::open($this->db->scalar('SELECT nik_enc FROM ct_candidates WHERE contract_id = ?', [$id]));
        if ($nik === null) {
            throw ApiException::notFound('Nomor identitas tidak ada.');
        }
        $this->audit->contract('identity.number_viewed', $c);

        return ['nik' => $nik];
    }

    // ------------------------------------------------------------------ draft

    public function save(array $data, ?int $id = null): array
    {
        $this->actor->require('contracts.manage', 'Anda tidak memiliki izin membuat kontrak.');
        $in = new Input($data);
        $outletId = $in->int('outlet_id', true, 1, 2147483647, 'Cabang');
        $row = [
            'candidate_name' => $in->str('candidate_name', 120, true, 'Nama calon karyawan'),
            'candidate_phone' => $in->str('candidate_phone', 24, false, 'Nomor WhatsApp'),
            'position' => $in->str('position', 120, true, 'Jabatan'),
            'salary' => $in->int('salary', true, 1, 2000000000, 'Gaji per bulan'),
            'start_date' => $in->date('start_date', true, 'Tanggal mulai bekerja'),
            'contract_type' => $in->enum('contract_type', array_keys(Templates::TYPES), null, 'Jenis kontrak'),
            'duration_months' => $in->int('duration_months', false, 1, 120, 'Lama kontrak'),
            'end_date' => $in->date('end_date', false, 'Tanggal selesai'),
            'extra_terms' => $in->str('extra_terms', 4000, false, 'Ketentuan tambahan'),
        ];
        foreach (['candidate_name', 'position'] as $k) {
            $row[$k] = $row[$k] !== null ? Normalizer::spaces($row[$k]) : null;
        }
        if ($row['candidate_phone'] !== null && ($row['candidate_phone'] = Normalizer::whatsapp($row['candidate_phone'])) === null) {
            $in->error('candidate_phone', 'Nomor WhatsApp tidak valid. Contoh: 0812 3456 7890.');
        }
        if ($row['contract_type'] === 'pkwtt') {
            $row['duration_months'] = $row['end_date'] = null;
        } elseif ($row['start_date'] !== null) {
            if ($row['duration_months'] !== null) {
                $row['end_date'] = Text::endDate($row['start_date'], $row['duration_months']);
            } elseif ($row['end_date'] === null) {
                $in->error('duration_months', 'Isi lama kontrak atau tanggal selesainya.');
            } elseif ($row['end_date'] <= $row['start_date']) {
                $in->error('end_date', 'Tanggal selesai harus setelah tanggal mulai.');
            }
        }
        if ($outletId !== null) {
            $o = Outlet::permits($outletId) ? Outlet::get($outletId) : null;
            if ($o === null || $o['status'] !== 'active') {
                $in->error('outlet_id', 'Pilih cabang yang aktif dari daftar.');
            }
        }
        $templateId = $in->int('template_id', true, 1, 2147483647, 'Template');
        $template = $templateId !== null ? $this->db->one('SELECT * FROM ct_templates WHERE id = ?', [$templateId]) : null;
        if ($templateId !== null && ($template === null || $template['contract_type'] !== $row['contract_type'])) {
            $in->error('template_id', 'Pilih template yang sesuai dengan jenis kontrak.');
        }
        $custom = is_array($data['content'] ?? null) ? Templates::validate($data['content'], $in) : null;
        $values = [];
        foreach (is_array($data['values'] ?? null) ? $data['values'] : [] as $k => $v) {
            if (is_string($k) && is_string($v) && preg_match('/^[a-z][a-z0-9_]{0,40}$/', $k) === 1) {
                if (mb_strlen($v) > 1000) {
                    $in->error("values.$k", 'Paling panjang 1.000 huruf.');
                }
                $values[$k] = Normalizer::spaces($v);
            }
        }
        $in->done();

        $id = $this->db->transaction(function () use ($id, $row, $outletId, $template, $custom, $values): int {
            $old = null;
            if ($id !== null) {
                $old = Flow::lock($this->db, $id);
                $this->scope($old);
                if ($old['status'] !== 'draft') {
                    throw ApiException::conflict('Hanya draft yang bisa diubah. Tarik dulu kontrak ini menjadi draft.', 'not_draft');
                }
            }
            $sameTemplate = $old !== null && (int) $old['template_id'] === (int) $template['id'];
            $content = $custom ?? ($sameTemplate ? json_decode((string) $old['content'], true) : Templates::contentOf(['sections' => json_decode((string) $template['sections'], true), 'fields' => json_decode((string) $template['fields'], true)] + $template));
            $content['values'] = array_intersect_key($values, array_flip(array_column($content['fields'], 'key')));
            $row += ['outlet_id' => $outletId, 'template_id' => (int) $template['id'], 'template_version' => $sameTemplate ? (int) $old['template_version'] : (int) $template['version'], 'content' => Templates::json($content)];
            if ($id === null) {
                $id = $this->db->insert('INSERT INTO ct_contracts (' . implode(', ', array_keys($row)) . ', created_by, created_by_name) VALUES (' . str_repeat('?, ', count($row)) . '?, ?)', [...array_values($row), $this->actor->userId, $this->actor->name]);
                $this->audit->contract('contract.created', $row + ['id' => $id, 'status' => 'draft'], ['custom_text' => $custom !== null]);
            } else {
                $this->db->run('UPDATE ct_contracts SET ' . implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($row))) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', [...array_values($row), $id]);
                $changed = array_values(array_filter(array_keys($row), static fn (string $k): bool => (string) $old[$k] !== (string) $row[$k]));
                if ($changed !== []) {
                    $this->audit->contract('contract.updated', array_merge($old, $row), ['fields' => $changed]);
                }
            }

            return $id;
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ issue and link

    /** Freezes company, outlet and signature, gives the contract its number, and makes the link. */
    public function issue(int $id): array
    {
        $this->issuer();
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if ($c['status'] !== 'draft') {
                throw ApiException::conflict('Link untuk kontrak ini sudah dibuat.', 'already_issued');
            }
            $content = json_decode((string) $c['content'], true);
            $missing = $this->missing($c, $content);
            if ($missing !== []) {
                throw new ApiException(422, 'contract_incomplete', 'Kontrak belum lengkap: ' . implode(', ', array_column($missing, 'label')) . '.', ['missing' => $missing]);
            }
            $v = $this->settings->values();
            $signature = $this->settings->signature();
            $set = [
                'snapshot' => Templates::json(['company' => $v, 'outlet' => Outlets::snapshot($this->outlets->get((int) $c['outlet_id'])), 'logo_file_id' => $v['logo_file_id'] !== null ? (int) $v['logo_file_id'] : null]),
                'signature_id' => (int) $signature['id'], 'issued_at' => gmdate('Y-m-d H:i:s'), 'issued_by_name' => $this->actor->name, 'contract_date' => Support::calendarToday(),
                'slug' => $c['slug'] ?? $this->links->slugFor((string) $c['candidate_name'], $id), 'number' => $c['number'] ?? $this->nextNumber((string) $v['number_format']), 'note_to_candidate' => null, 'data_approved_at' => null,
            ];
            $this->links->create($id, (int) $v['link_days'], $this->actor->name);
            Flow::move($this->db, $this->audit, $c, 'waiting_data', 'contract.issued', $set, ['link_days' => (int) $v['link_days'], 'signature' => (int) $signature['id']]);
        });

        return $this->get($id);
    }

    public function renewLink(int $id): array
    {
        $this->issuer();
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if (in_array($c['status'], ['draft', 'cancelled'], true) || $c['purged_at'] !== null) {
                throw ApiException::conflict($c['status'] === 'draft' ? 'Kontrak ini masih draft. Tekan Generate Link Kontrak.' : 'Kontrak ini sudah tidak aktif. Buat kontrak baru.', 'link_not_possible');
            }
            $v = $this->settings->values();
            $this->links->create($id, (int) $v[$c['status'] === 'completed' ? 'download_days' : 'link_days'], $this->actor->name);
            if ($c['status'] === 'expired') {
                $hasDoc = $c['data_at'] !== null && $this->db->scalar('SELECT COUNT(*) FROM ct_documents WHERE contract_id = ?', [$id]) > 0;
                Flow::move($this->db, $this->audit, $c, $c['data_at'] === null ? 'waiting_data' : ($hasDoc ? 'waiting_signature' : 'data_complete'), 'link.renewed');
            } else {
                $this->audit->contract('link.renewed', $c);
            }
        });

        return $this->get($id);
    }

    public function disableLink(int $id): array
    {
        $this->issuer();
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if (!$this->links->revoke($id, 'disabled')) {
                throw ApiException::conflict('Link kontrak ini sudah tidak aktif.', 'link_inactive');
            }
            $this->audit->contract('link.disabled', $c);
        });

        return $this->get($id);
    }

    public function linkCopied(int $id): array
    {
        $this->issuer();
        $this->audit->contract('link.copied', $this->find($id));

        return ['ok' => true];
    }

    /** Back to draft to change something; the link stops working at once. */
    public function withdraw(int $id): array
    {
        $this->issuer();
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            $this->links->revoke($id, 'withdrawn');
            Flow::move($this->db, $this->audit, $c, 'draft', 'contract.withdrawn', ['issued_at' => null, 'contract_date' => null, 'snapshot' => null, 'signature_id' => null, 'data_approved_at' => null]);
        });

        return $this->get($id);
    }

    public function cancel(int $id, array $data): array
    {
        $in = new Input($data);
        $reason = $in->str('reason', 500, true, 'Alasan');
        $in->done();
        $this->db->transaction(function () use ($id, $reason): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if ($c['status'] !== 'draft') {
                $this->issuer();
            }
            $this->links->revoke($id, 'cancelled');
            Flow::move($this->db, $this->audit, $c, 'cancelled', 'contract.cancelled', ['cancelled_at' => gmdate('Y-m-d H:i:s'), 'cancel_reason' => $reason], ['reason' => $reason]);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ checking the candidate's data

    public function approveData(int $id): array
    {
        $this->reader();
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if ($c['status'] !== 'data_complete') {
                throw ApiException::conflict('Tidak ada data yang menunggu diperiksa.', 'nothing_to_review');
            }
            $this->db->run('UPDATE ct_contracts SET data_approved_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
            $c['data_approved_at'] = gmdate('Y-m-d H:i:s');
            Candidate::offer($this->db, $this->audit, $c);
        });

        return $this->get($id);
    }

    public function askCorrection(int $id, array $data): array
    {
        $this->reader();
        $in = new Input($data);
        $note = $in->str('note', 500, true, 'Catatan');
        $in->done();
        $this->db->transaction(function () use ($id, $note): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            Flow::move($this->db, $this->audit, $c, 'waiting_data', 'data.returned', ['note_to_candidate' => $note, 'data_approved_at' => null], ['note' => $note]);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ after the end

    /** A finished contract never changes: a revision is a new contract that refers to it. */
    public function revise(int $id): array
    {
        $this->actor->require('contracts.manage', 'Anda tidak memiliki izin membuat kontrak.');
        $new = $this->db->transaction(function () use ($id): int {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if (!in_array($c['status'], ['completed', 'cancelled', 'expired'], true)) {
                throw ApiException::conflict('Kontrak ini belum selesai. Tarik menjadi draft untuk mengubahnya.', 'not_finished');
            }
            $row = array_intersect_key($c, array_flip(['contract_type', 'outlet_id', 'template_id', 'template_version', 'candidate_name', 'candidate_phone', 'position', 'salary', 'start_date', 'end_date', 'duration_months', 'extra_terms', 'content']))
                + ['revision_of' => (int) $c['id'], 'revision_no' => (int) $c['revision_no'] + 1];
            $new = $this->db->insert('INSERT INTO ct_contracts (' . implode(', ', array_keys($row)) . ', created_by, created_by_name) VALUES (' . str_repeat('?, ', count($row)) . '?, ?)', [...array_values($row), $this->actor->userId, $this->actor->name]);
            $this->audit->contract('contract.revision_made', $c, ['new_id' => $new]);
            $this->audit->contract('contract.created', $row + ['id' => $new, 'status' => 'draft'], ['revision_of' => $c['number'] ?? $c['id']]);

            return $new;
        });

        return $this->get($new);
    }

    /** Owner: erases the identity photo and number for good. The signed PDF of a finished contract stays. */
    public function purge(int $id): array
    {
        if (!$this->actor->isOwner()) {
            throw ApiException::forbidden('Data pribadi hanya dapat dihapus oleh Owner.', 'owner_only');
        }
        $this->db->transaction(function () use ($id): void {
            $c = Flow::lock($this->db, $id);
            $this->scope($c);
            if (!in_array($c['status'], ['completed', 'cancelled', 'expired'], true)) {
                throw ApiException::conflict('Proses kontrak ini masih berjalan.', 'still_running');
            }
            Maintenance::purgeContract($this->db, $this->files, $this->audit, $c);
        });

        return $this->get($id);
    }

    // ------------------------------------------------------------------ shared with the candidate side

    /** @return array<string, mixed> */
    public function document(array $c): array
    {
        $offered = in_array($c['status'], ['waiting_signature', 'completed'], true) ? $this->db->one('SELECT body_enc FROM ct_documents WHERE contract_id = ? ORDER BY version DESC LIMIT 1', [$c['id']]) : null;
        if ($offered !== null && $offered['body_enc'] !== '') {
            return json_decode((string) Crypto::open((string) $offered['body_enc']), true);
        }
        $content = json_decode((string) $c['content'], true);
        $cand = $this->db->one('SELECT * FROM ct_candidates WHERE contract_id = ?', [$c['id']]);
        $candidate = $cand !== null && $cand['submitted_at'] !== null ? Candidate::forDocument($cand) : null;
        if ($c['snapshot'] !== null) {
            $s = json_decode((string) $c['snapshot'], true);

            return Document::build($c, $content, $s['company'], $s['outlet'], $candidate, $s['logo_file_id']);
        }
        $v = $this->settings->values();

        return Document::build($c, $content, $v, Outlets::snapshot($this->outlets->get((int) $c['outlet_id'])), $candidate, $v['logo_file_id'] !== null ? (int) $v['logo_file_id'] : null);
    }

    private function logo(array $doc): string
    {
        return $doc['logo_file_id'] !== null ? $this->files->bytes((int) $doc['logo_file_id']) : Settings::defaultLogo();
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array{key: string, label: string, where: string}> */
    private function missing(array $c, array $content): array
    {
        $v = $this->settings->values();
        $outlet = $this->outlets->get((int) $c['outlet_id']);
        $all = array_merge(Settings::missingCompany($v, $this->settings->signature() !== null), $outlet['missing'],
            Document::missing($content, Document::values($c, $v, Outlets::snapshot($outlet), null, $content['values'] ?? [])));
        // The same gap can be found twice (as a setting and as a word in the text): name it once.
        $same = ['nama_perusahaan' => 'company_name', 'wakil_perusahaan' => 'representative_name', 'jabatan_wakil' => 'representative_position', 'alamat_perusahaan' => 'address',
            'alamat_cabang' => 'address', 'kota_cabang' => 'regency_code', 'wilayah_cabang' => 'regency_code', 'penanggung_jawab_cabang' => 'pic_name', 'jam_operasional' => 'open_hours', 'hari_kerja' => 'work_days', 'jam_masuk' => 'shift_start', 'jam_selesai' => 'shift_end'];
        $out = [];
        foreach ($all as $m) {
            $out[$same[$m['key']] ?? $m['key']] ??= $m;
        }

        return array_values($out);
    }

    private function nextNumber(string $format): string
    {
        $today = Support::calendarToday();
        $year = substr($today, 0, 4);
        do {
            $this->db->run('INSERT INTO ct_counters (seq_key, period, last_value) VALUES (\'contract\', ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last_value = LAST_INSERT_ID(last_value + 1)', [$year]);
            $n = (int) $this->db->scalar('SELECT LAST_INSERT_ID()');
            $number = strtr($format, ['{NO}' => sprintf('%03d', $n), '{BULAN}' => Text::roman((int) substr($today, 5, 2)), '{TAHUN}' => $year]);
        } while ($this->db->scalar('SELECT id FROM ct_contracts WHERE number = ?', [$number]) !== null);

        return $number;
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function filter(array $f): array
    {
        $ids = array_column(array_filter(Outlet::every(), static fn (array $o): bool => Outlet::permits((int) $o['id'])), 'id');
        $where = ['c.outlet_id IN (' . (implode(',', array_map('intval', $ids)) ?: '0') . ')'];
        $params = [];
        if (!empty($f['outlet_id'])) {
            $where[] = 'c.outlet_id = ?';
            $params[] = (int) $f['outlet_id'];
        }
        if (!empty($f['search'])) {
            $where[] = '(c.candidate_name LIKE ? OR c.number LIKE ? OR c.position LIKE ? OR k.full_name LIKE ?)';
            array_push($params, ...array_fill(0, 4, Support::like((string) $f['search'])));
        }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            if (!empty($f[$k])) {
                $where[] = "c.created_at $op ?";
                $params[] = (new \DateTimeImmutable($k === 'to' ? Outlet::addDays((string) $f[$k], 1) : (string) $f[$k], Support::timezone()))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }

        return [implode(' AND ', $where), $params];
    }

    private function row(array $c): array
    {
        return [
            'id' => (int) $c['id'], 'number' => $c['number'], 'status' => (string) $c['status'], 'status_label' => Flow::LABELS[$c['status']],
            'candidate_name' => (string) $c['candidate_name'], 'outlet_id' => (int) $c['outlet_id'], 'outlet_name' => Outlet::name((int) $c['outlet_id']),
            'position' => (string) $c['position'], 'salary' => (int) $c['salary'], 'contract_type' => (string) $c['contract_type'], 'type_label' => Templates::TYPES[$c['contract_type']],
            'start_date' => $c['start_date'], 'end_date' => $c['end_date'], 'created_at' => (string) $c['created_at'], 'created_by' => $c['created_by_name'], 'updated_at' => (string) $c['updated_at'],
            'revision_no' => (int) $c['revision_no'],
        ];
    }

    private function find(int $id): array
    {
        $this->reader();
        Maintenance::expire($this->db, $id);
        $c = $this->db->one('SELECT * FROM ct_contracts WHERE id = ?', [$id]) ?? throw ApiException::notFound('Kontrak tidak ditemukan.', 'contract_not_found');
        $this->scope($c);

        return $c;
    }

    private function scope(array $c): void
    {
        $this->reader();
        if (!Outlet::permits((int) $c['outlet_id'])) {
            throw ApiException::notFound('Kontrak tidak ditemukan.', 'contract_not_found');
        }
    }

    private function reader(): void
    {
        $this->actor->require('contracts.manage', 'Kontrak kerja hanya dapat dibuka oleh Owner dan Admin.');
    }

    private function issuer(): void
    {
        $this->actor->require('contracts.issue', 'Menerbitkan kontrak dengan tanda tangan perusahaan hanya dapat dilakukan oleh Owner, atau Admin yang diizinkan Owner di Pengaturan.');
    }
}
