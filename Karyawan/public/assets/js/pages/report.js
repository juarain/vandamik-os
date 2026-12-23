// Opening / closing store report: tick tasks, take photos, see example photos, send.
import { html, useState, useMemo, useApi, api, toast, can, outlet, timeOnly, dateOnly, dateTime } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Textarea, Badge, PageHead, Photo, PhotoViewer, ConfirmSheet, Pager, Segmented, outletLabel } from '../ui.js';
import { CameraScreen, DraftNote, clearDraft, useDraft } from '../kit.js';
import { addUpload, uploadGate, usePagePhotos, UploadNote, UploadTile } from '../upload.js';
import { ReportBadge, REPORT_KINDS, longDate, photoForm, photoStamp } from '../hr.js';

/** Tasks in the Admin's order; a heading appears where the group changes, tasks are never moved for it. */
function sections(items) {
  const out = [];
  for (const i of items) {
    const name = i.category || '';
    if (!out.length || out[out.length - 1].name !== name) out.push({ name, items: [] });
    out[out.length - 1].items.push(i);
  }
  return out;
}

function PhotoRow({ photos, uploads = [], onView, onRemove, onRemoved }) {
  const [gone, setGone] = useState(null);
  if (!photos?.length && !uploads.length) return null;
  const remove = async (p) => { setGone(p.id); try { await onRemove(p); } finally { setGone(null); } };
  return html`<div class="photo-row">
    ${photos.map((p) => html`<div class=${'ph' + (gone === p.id ? ' is-busy' : '')} key=${p.id}>
      <${Photo} src=${p.url} onClick=${() => onView(p.url)} alt="Foto bukti" />
      ${onRemove ? html`<button type="button" class="ph-x" aria-label="Hapus foto" disabled=${gone !== null} onClick=${() => remove(p)}>${gone === p.id ? html`<span class="spinner" />` : html`<${Icon} name="x" size="14" />`}</button>` : null}
    </div>`)}
    ${uploads.map((j) => html`<${UploadTile} key=${j.key} job=${j} onRemove=${onRemoved} />`)}
  </div>`;
}

const groupOf = (kind, date) => `laporan-${kind}-${date}`;

/** Sends one photo of a task. It starts at once and goes on when the employee opens another page. */
function sendPhoto(kind, date, itemId, file, info) {
  return addUpload({
    group: groupOf(kind, date), meta: { item: itemId }, file,
    send: (j, net) => api(`reports/${kind}/items/${itemId}/photos`, { method: 'POST', form: photoForm(file, info, { upload_key: j.key }), ...net }),
    discard: (r) => api(`reports/${kind}/photos/${r.photo.id}`, { method: 'DELETE' }),
    photo: (r) => r.photo.url,
  });
}

const NO_DRAFT = { restoredAt: null, clear() {} };

function TaskCard({ item, kind, date, editable, missing, onChanged, onView, uploads, preview }) {
  const [busy, setBusy] = useState(false);
  const [camera, setCamera] = useState(false);
  const [note, setNote, draft] = preview ? [item.note || '', preview, NO_DRAFT] : useDraft(`laporan-${kind}-tugas-${item.item_id}`, item.note || '');
  const [noteOpen, setNoteOpen] = useState(!!item.note || !!draft.restoredAt);
  const [more, setMore] = useState(false);
  const save = async (body) => {
    setBusy(true);
    try { await api(`reports/${kind}/items/${item.item_id}`, { method: 'POST', body }); if ('note' in body) draft.clear(); await onChanged(); } catch (e) { toast(e.message, 'error'); } finally { setBusy(false); }
  };
  const remove = async (p) => {
    try { await api(`reports/${kind}/photos/${p.id}`, { method: 'DELETE' }); await onChanged(); } catch (e) { toast(e.message, 'error'); }
  };
  const need = item.photos_needed;
  const have = item.photos.length;
  const coming = have + uploads.filter((j) => j.state !== 'failed').length; // stored, or on its way
  const folded = item.checked && !missing && !more; // a finished task only needs one line
  const detail = item.description || item.instructions || item.example_photo;
  // The camera stays open until the task has the photos it needs.
  const taken = async (file, info) => { sendPhoto(kind, date, item.item_id, file, info); return coming + 1 < need ? 'again' : undefined; };
  return html`<div class=${'task' + (item.checked ? ' done' : '') + (missing ? ' missing' : '')} id=${'task-' + item.item_id}>
    <label class="task-check">
      ${busy ? html`<span class="spinner" role="status" aria-label="Menyimpan" />` : html`<input type="checkbox" checked=${item.checked} disabled=${!editable} onClick=${preview ? (e) => { e.preventDefault(); preview(); } : undefined} onChange=${(e) => { if (!preview) save({ checked: e.currentTarget.checked }); }} />`}
      <span class="grow">
        <b>${item.title}</b>
        ${item.checked && item.checked_by_name ? html`<span class="subtle">${item.checked_by_name} · ${timeOnly(item.checked_at)}</span>`
          : html`<span class="row-wrap" style="gap:6px;margin-top:3px">
            ${item.late ? html`<${Badge} kind="danger" plain>Terlambat, jadwalnya ${dateOnly(item.due_date)}<//>` : null}
            ${item.repeat ? html`<${Badge} plain>${item.repeat}${item.next_due ? ' · berikutnya ' + dateOnly(item.next_due) : ''}<//>` : null}
            ${item.is_required ? null : html`<${Badge} plain>Boleh dilewati<//>`}
            ${need ? html`<${Badge} kind=${have >= need ? 'success' : 'warning'} plain>Foto ${have} dari ${need}<//>` : null}</span>`}
      </span>
      ${item.checked && !missing && (detail || editable) ? html`<button type="button" class="btn btn-sm btn-ghost btn-icon" aria-expanded=${more} aria-label=${more ? 'Tutup rincian' : 'Buka rincian'} onClick=${(e) => { e.preventDefault(); setMore(!more); }}><${Icon} name=${more ? 'up' : 'down'} size="18" class="" /></button>` : null}
    </label>
    ${!folded && item.description ? html`<p class="muted task-desc">${item.description}</p>` : null}
    ${!folded && item.instructions ? html`<div class="instr"><${Icon} name="info" size="16" class="" /><span>${item.instructions}</span></div>` : null}
    ${!folded && item.example_photo ? html`<button type="button" class="example" onClick=${() => onView(item.example_photo, 'Contoh: ' + item.title)}>
      <${Photo} src=${item.example_photo} alt="" /><span>Contoh yang benar<small>Ketuk untuk memperbesar</small></span></button>` : null}
    <${PhotoRow} photos=${item.photos} uploads=${uploads} onView=${(u) => onView(u, item.title)} onRemove=${editable ? remove : null} onRemoved=${onChanged} />
    ${missing ? html`<div class="error-line"><${Icon} name="alert" size="14" class="" /> ${missing.reason}</div>` : null}
    ${editable && !folded ? html`<div class="row-wrap">
      ${need || item.photo_required ? html`<${Button} kind=${coming < need ? 'primary' : ''} icon="camera" disabled=${coming >= 10} onClick=${() => { if (preview) preview(); else setCamera(true); }}>${coming ? 'Tambah foto' : 'Ambil foto'}<//>` : null}
      ${noteOpen ? null : html`<${Button} kind="ghost" icon="edit" onClick=${() => { if (preview) preview(); else setNoteOpen(true); }}>Catatan<//>`}
    </div>
    ${noteOpen ? html`<div class="row" style="align-items:flex-end">
      <${Textarea} value=${note} onInput=${setNote} maxlength="500" rows="2" placeholder="Tulis catatan untuk tugas ini" />
      ${note.trim() !== (item.note || '') ? html`<${Button} loading=${busy} onClick=${() => save({ note: note.trim() || null })}>Simpan<//>` : null}
    </div>` : null}` : item.note ? html`<p class="subtle">Catatan: ${item.note}</p>` : null}
    ${camera ? html`<${CameraScreen} title=${item.title} hint=${need > 1 && coming < need ? `Foto ${coming + 1} dari ${need}` : item.instructions ? null : 'Foto harus jelas dan tidak gelap'}
      stamp=${photoStamp(REPORT_KINDS[kind], item.title)} onDone=${taken} onClose=${() => setCamera(false)} />` : null}
  </div>`;
}

export function ReportFill({ params }) {
  const kind = params.kind;
  const { data, error, loading, reload } = useApi(REPORT_KINDS[kind] ? `reports/${kind}/current` : null);
  if (!REPORT_KINDS[kind]) return html`<${Empty} icon="search" title="Laporan tidak dikenal" />`;
  if (loading && !data) return html`<${Loading} rows=${6} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;

  // Not yet: only the reason is shown, nothing of the report itself.
  if (data.status === 'locked') {
    const early = data.locked.code === 'closing_not_open';
    return html`<div class="stack">
      <${PageHead} back="#/" title=${REPORT_KINDS[kind]} />
      <${Empty} icon=${early ? 'clock' : 'lock'} title=${early ? 'Belum waktunya tutup toko' : 'Belum bisa diisi'}>${data.locked.message}<div style="margin-top:14px"><a class="btn btn-primary" href="#/">Ke halaman Hari Ini</a></div><//>
    </div>`;
  }
  return html`<${ReportView} kind=${kind} data=${data} reload=${reload} />`;
}

/**
 * The report as the employee fills it in. The Admin's Preview uses this same component with preview = a function
 * that says nothing is saved: every control looks the same, but no request is sent and nothing is kept.
 */
export function ReportView({ kind, data, reload, preview }) {
  const [view, setView] = useState(null);
  const [note, setNote, draft] = preview ? ['', preview, NO_DRAFT] : useDraft('laporan-' + kind, '');
  const [busy, setBusy] = useState(false);
  const [missing, setMissing] = useState(null);
  const stored = data.items.flatMap((i) => i.photos.map((p) => p.id));
  const uploads = usePagePhotos(preview ? 'preview' : groupOf(kind, data.business_date), stored, reload);
  const groups = useMemo(() => sections(data.items), [data]);

  // Problems are only pointed out after the employee tried to send, not while still working.
  const miss = Object.fromEntries((missing ?? []).map((m) => [m.item_id, m]));
  const left = (data.missing ?? []).length;
  const editable = data.can_edit && data.status !== 'submitted';
  const gate = uploadGate(uploads);
  const submit = async () => {
    if (preview) { preview(); return; }
    setBusy(true);
    try {
      await api(`reports/${kind}/submit`, { method: 'POST', body: { note: note.trim() || null, photo_ids: stored } });
      toast(REPORT_KINDS[kind] + ' terkirim.', 'success');
      draft.clear();
      data.items.forEach((i) => clearDraft(`laporan-${kind}-tugas-${i.item_id}`));
      setMissing([]);
      reload();
    } catch (e) {
      if (e.code === 'report_incomplete') {
        setMissing(e.details.missing || []);
        const first = (e.details.missing || [])[0];
        if (first) document.getElementById('task-' + first.item_id)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      toast(e.message, 'error');
      reload();
    } finally { setBusy(false); }
  };

  return html`<div class="stack">
    <${PageHead} back=${preview ? undefined : '#/'} title=${REPORT_KINDS[kind]} subtitle=${[longDate(data.business_date), outlet().items.length > 1 ? data.outlet_name : null].filter(Boolean).join(' · ')} actions=${html`<${ReportBadge} status=${data.status} />`} />
    ${data.status === 'submitted' ? html`<${Alert} kind="success">Dikirim oleh <b>${data.submitted_by_name}</b> pukul ${timeOnly(data.submitted_at)}.${data.incomplete ? ' Dikirim dengan izin Admin walau belum lengkap.' : ''}<//>` : null}
    ${!data.can_edit && data.status !== 'submitted' ? html`<${Alert} kind="warning">${data.locked?.message || 'Laporan ini hanya bisa dibaca.'}<//>` : null}
    ${data.items.length === 0 ? html`<${Empty} icon="clipboard" title="Tidak ada tugas hari ini">Tidak ada yang perlu dilaporkan untuk Anda. Lanjutkan ke langkah berikutnya di halaman Hari Ini.<//>` : html`
    <div class="progress-line"><div class="bar"><span style=${`width:${data.progress.total ? Math.round((data.progress.done / data.progress.total) * 100) : 0}%`} /></div>
      <span class="subtle">${data.progress.done} dari ${data.progress.total} tugas selesai</span></div>`}
    ${groups.map((g, n) => html`<section class="stack-sm" key=${n + g.name}>
      ${g.name || groups.length > 1 ? html`<div class="section-title">${g.name || 'Lainnya'}</div>` : null}
      ${g.items.map((i) => html`<${TaskCard} key=${i.item_id} item=${i} kind=${kind} date=${data.business_date} editable=${editable} missing=${miss[i.item_id]} preview=${preview}
        uploads=${uploads.filter((j) => j.meta.item === i.item_id)} onChanged=${() => { setMissing(null); return reload(); }} onView=${(src, title) => setView({ src, title })} />`)}
    </section>`)}
    ${data.status === 'submitted' && data.note ? html`<p class="muted">Catatan: ${data.note}</p>` : null}
    ${editable && data.items.length ? html`
      <${Field} label="Catatan laporan (boleh kosong)"><${Textarea} value=${note} onInput=${setNote} rows="2" maxlength="1000" placeholder="Misalnya: lampu depan mati satu" /><//>
      <${DraftNote} draft=${draft} />
      <div class="sticky-foot">
        <${UploadNote} jobs=${uploads} />
        ${left && !gate.wait ? html`<span class="subtle" style="text-align:center">${left} tugas wajib belum lengkap</span>` : null}
        <${Button} kind="primary" size="lg" block icon="check" loading=${busy} disabled=${gate.wait} onClick=${submit}>${gate.label || 'Kirim laporan'}<//>
      </div>` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  </div>`;
}

// ------------------------------------------------------------------ history & detail (Admin and staff)

export function ReportList({ query }) {
  const [kind, setKind] = useState(query.kind || '');
  const [page, setPage] = useState(1);
  const { data, error, reload } = useApi('reports', { kind, page });
  return html`<div class="stack">
    <${PageHead} title="Laporan Toko" />
    <${Segmented} label="Jenis laporan" value=${kind} onChange=${(v) => { setKind(v); setPage(1); }} options=${[{ value: '', label: 'Semua' }, { value: 'opening', label: 'Buka toko' }, { value: 'closing', label: 'Tutup toko' }]} />
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="clipboard" title="Belum ada laporan" />` : html`
      <ul class="list card">${data.items.map((r) => html`<li key=${r.id}><a class="list-item top" href=${'#/laporan-detail/' + r.id}>
        <div class="grow">
          <div class="title">${REPORT_KINDS[r.kind] || r.label}${outletLabel(r.outlet_name) ? ' · ' + r.outlet_name : ''}</div>
          <div class="meta">${longDate(r.business_date)} · ${r.status === 'submitted' ? 'Dikirim ' + (r.submitted_by_name || '') + ' ' + timeOnly(r.submitted_at) : 'Dimulai ' + (r.created_by_name || '')}</div>
          <div class="row-wrap" style="margin-top:4px"><${ReportBadge} status=${r.status} />${r.late ? html`<${Badge} kind="danger">Terlambat<//>` : null}<span class="subtle">${r.progress.done} dari ${r.progress.total} tugas</span>${r.incomplete ? html`<${Badge} kind="warning">Belum lengkap (izin Admin)<//>` : null}</div>
        </div><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

export function ReportDetail({ params }) {
  const { data, error, loading, reload } = useApi('reports/' + params.id);
  const [view, setView] = useState(null);
  const [reopen, setReopen] = useState(false);
  if (loading && !data) return html`<${Loading} rows=${6} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<div class="stack">
    <${PageHead} back title=${REPORT_KINDS[data.kind] || data.label} subtitle=${longDate(data.business_date)} actions=${html`<${ReportBadge} status=${data.status} />`} />
    <dl class="kv card card-pad">
      ${outlet().items.length > 1 ? html`<dt>Cabang</dt><dd>${data.outlet_name}</dd>` : null}
      <dt>Dimulai</dt><dd>${data.created_by_name || '—'}</dd>
      <dt>Dikirim</dt><dd>${data.submitted_at ? data.submitted_by_name + ' · ' + dateTime(data.submitted_at) : 'Belum'}</dd>
      <dt>Selesai</dt><dd>${data.progress.done} dari ${data.progress.total} tugas</dd>
      ${data.note ? html`<dt>Catatan</dt><dd>${data.note}</dd>` : null}
    </dl>
    ${data.incomplete ? html`<${Alert} kind="warning">Laporan ini dikirim belum lengkap dengan izin Admin.<//>` : null}
    ${data.items.map((i) => html`<div class=${'task' + (i.checked ? ' done' : '')} key=${i.item_id}>
      <div class="row" style="align-items:flex-start"><${Icon} name=${i.checked ? 'checkCircle' : 'circle'} class=${'icon ' + (i.checked ? 'plus' : 'muted')} />
        <div class="grow"><b>${i.title}</b>${i.category ? html`<span class="subtle"> · ${i.category}</span>` : null}
          ${i.checked_by_name ? html`<div class="subtle">${i.checked_by_name} · ${timeOnly(i.checked_at)}</div>` : null}
          ${i.note ? html`<div class="muted">Catatan: ${i.note}</div>` : null}</div></div>
      <${PhotoRow} photos=${i.photos} onView=${(u) => setView({ src: u, title: i.title })} />
    </div>`)}
    ${can('override') && data.status === 'submitted' ? html`<${Button} icon="undo" onClick=${() => setReopen(true)}>Minta perbaikan<//>` : null}
    ${reopen ? html`<${ConfirmSheet} title="Minta perbaikan laporan?" message="Laporan dibuka kembali dan harus dikirim ulang oleh karyawan. Alasannya dicatat." reason reasonRequired reasonLabel="Alasan"
      confirmLabel="Buka kembali" kind="primary" onClose=${() => setReopen(false)}
      onConfirm=${async (reason) => { await api(`reports/${data.id}/reopen`, { method: 'POST', body: { reason } }); toast('Laporan dibuka kembali.', 'success'); reload(); }} />` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  </div>`;
}
