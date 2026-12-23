// Physical stock count: staff type what is really there (blind), Admin compares it with the system.
import { html, useState, useRef, useEffect, useApi, api, toast, can, session, timeOnly, dateTime, qty, normalizeDecimal } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Textarea, Badge, PageHead, Photo, PhotoViewer, DecimalInput, ConfirmSheet, Pager, Segmented, Qty } from '../ui.js';
import { DraftNote, useDraft, clearDraft } from '../kit.js';
import { UploadNote, uploadGate, usePagePhotos } from '../upload.js';
import { CountBadge, PhotoButton, PhotoRow, photoStamp, plainQty, longDate, useRange } from '../stk.js';

const COND = { ok: 'Baik', damaged: 'Ada yang rusak', empty: 'Habis' };

/** One raw material. The number saves itself shortly after typing (and is kept on the phone until it is saved). */
function CountLine({ date, line: l, uploads, editable, missing, onChanged, onView }) {
  const have = l.photos.length + uploads.length;
  const key = `hitung-${date}-${l.item_id}`;
  const start = { val: l.condition === 'empty' ? '0' : plainQty(l.physical_qty), cond: l.condition || 'ok', note: l.note || '' };
  const [f, setF, draft] = useDraft(key, start);
  const [state, setState] = useState(draft.restoredAt ? 'typing' : l.physical_qty !== null ? 'saved' : 'empty'); // empty | typing | saving | saved | error
  const [err, setErr] = useState(null);
  const timer = useRef(null);
  const latest = useRef(f);
  latest.current = f;

  const save = async () => {
    clearTimeout(timer.current);
    const v = latest.current;
    const n = v.cond === 'empty' ? '0' : normalizeDecimal(v.val);
    if (n === null) { setState('empty'); return; }
    if (v.cond === 'damaged' && !v.note.trim()) { setErr('Tulis berapa yang rusak dan kenapa.'); return; }
    setState('saving');
    setErr(null);
    try {
      await api('counts/current/items/' + l.item_id, { method: 'POST', body: { physical_qty: n, condition: v.cond, note: v.note.trim() || null } });
      if (latest.current === v) { draft.clear(); setState('saved'); }
      onChanged();
    } catch (e) { setErr(e.fields ? Object.values(e.fields)[0] : e.message); setState('error'); }
  };
  const put = (patch, wait = 1200) => {
    const v = { ...latest.current, ...patch };
    latest.current = v;
    setF(v);
    setErr(null);
    setState('typing');
    clearTimeout(timer.current);
    timer.current = setTimeout(save, wait);
  };
  useEffect(() => { if (draft.restoredAt && editable) timer.current = setTimeout(save, 400); return () => clearTimeout(timer.current); }, []);

  const mark = { saving: html`<span class="spinner" aria-label="Menyimpan" />`, saved: html`<span class="ok-mark"><${Icon} name="check" size="16" class="" /> Tersimpan</span>`, typing: html`<span class="subtle">Belum tersimpan</span>` }[state] || null;
  if (!editable) {
    return html`<div class=${'line' + (l.physical_qty !== null ? ' good' : '')}>
      <div class="between"><b class="nm">${l.name}</b>${l.physical_qty !== null ? html`<b><${Qty} value=${l.physical_qty} unit=${l.unit} /></b>` : html`<span class="subtle">Belum dihitung</span>`}</div>
      ${l.condition !== 'ok' || l.note ? html`<span class="subtle">${[l.condition !== 'ok' ? COND[l.condition] : null, l.note].filter(Boolean).join(' · ')}</span>` : null}
      <${PhotoRow} photos=${l.photos} onView=${(u) => onView(u, l.name)} />
    </div>`;
  }
  return html`<div class=${'line' + (state === 'saved' ? ' good' : '') + (missing ? ' missing' : '')} id=${'line-' + l.item_id}>
    <div class="between"><b class="nm">${l.name}</b>${mark}</div>
    ${l.instructions ? html`<span class="subtle">${l.instructions}</span>` : null}
    ${l.example_photo ? html`<button type="button" class="example" onClick=${() => onView(l.example_photo, 'Contoh: ' + l.name)}><${Photo} src=${l.example_photo} alt="" /><span>Contoh foto<small>Ketuk untuk memperbesar</small></span></button>` : null}
    ${f.cond === 'empty' ? html`<div class="between"><b class="minus">Habis</b><button type="button" class="link" onClick=${() => { put({ cond: 'ok', val: '' }, 1e7); setState('empty'); }}>Ternyata masih ada</button></div>`
      : html`<div class="count-in"><div class="input-group big"><${DecimalInput} aria-label=${'Jumlah ' + l.name} value=${f.val} onInput=${(v) => put({ val: v })} onBlur=${() => { if (state === 'typing') save(); }} placeholder="0" /><span class="addon">${l.unit}</span></div>
        <${Button} onClick=${() => { put({ cond: 'empty', val: '0' }, 1e7); return save(); }}>Habis<//></div>`}
    ${f.cond === 'damaged' ? html`<${Field} label="Berapa yang rusak, dan kenapa?"><${Textarea} value=${f.note} onInput=${(v) => put({ note: v })} rows="2" maxlength="500" placeholder="Misalnya: 2 botol pecah" /><//>
      <span class="subtle">Supaya nilainya tercatat, laporkan juga di <a href="#/lapor"><b>Lapor Stok</b></a>, pilih Rusak.</span>
      <button type="button" class="link-btn" onClick=${() => put({ cond: 'ok', note: '' }, 100)}>Tidak ada yang rusak</button>` : null}
    <div class="row-wrap">
      ${l.photo_required || have ? html`<${PhotoButton} kind=${l.photo_required && !have ? 'primary' : ''} label=${have ? 'Tambah foto' : 'Ambil foto'} title=${l.name} stamp=${photoStamp('Hitung stok', l.name)}
        to=${{ group: 'hitung-' + date, meta: { item: l.item_id }, path: `counts/current/items/${l.item_id}/photos`, remove: (id) => 'counts/current/photos/' + id }} />` : null}
      ${f.cond === 'ok' ? html`<button type="button" class="link" style="min-height:40px" onClick=${() => put({ cond: 'damaged' }, 1e7)}>Ada yang rusak?</button>` : null}
    </div>
    <${PhotoRow} photos=${l.photos} uploads=${uploads} onRemoved=${onChanged} onView=${(u) => onView(u, l.name)} onRemove=${async (p) => { try { await api('counts/current/photos/' + p.id, { method: 'DELETE' }); await onChanged(); } catch (e) { toast(e.message, 'error'); } }} />
    ${err ? html`<div class="error-line"><${Icon} name="alert" size="14" class="" /> ${err}${state === 'error' ? html` <button type="button" class="link" onClick=${save}>Coba lagi</button>` : null}</div>` : null}
    ${missing && !err ? html`<div class="error-line"><${Icon} name="alert" size="14" class="" /> ${missing.reason}</div>` : null}
  </div>`;
}

export function CountPage() {
  const { data, error, loading, reload } = useApi('counts/current');
  const [view, setView] = useState(null);
  const [missing, setMissing] = useState(null);
  const [note, setNote, draft] = useDraft('hitung-catatan', '');
  const uploads = usePagePhotos('hitung-' + data?.business_date, (data?.lines || []).flatMap((l) => l.photos.map((p) => p.id)), reload);
  const gate = uploadGate(uploads);
  if (loading && !data) return html`<${Loading} rows=${5} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const miss = Object.fromEntries((missing || []).map((m) => [m.item_id, m]));
  const edit = data.can_edit;
  const left = data.progress.total - data.progress.done;
  const submit = async () => {
    try {
      await api('counts/current/submit', { method: 'POST', body: { note: note.trim() || null } });
      toast('Hitungan stok terkirim ke Admin.', 'success');
      draft.reset();
      data.lines.forEach((l) => clearDraft(`hitung-${data.business_date}-${l.item_id}`));
      setMissing(null);
      window.scrollTo(0, 0);
      await reload();
    } catch (e) {
      if (e.code === 'report_incomplete') {
        const m = e.details.missing || [];
        setMissing(m);
        document.getElementById('line-' + m[0]?.item_id)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      toast(e.message, 'error');
    }
  };
  return html`<div class="stack">
    <${PageHead} title="Hitung Stok" subtitle=${longDate(data.business_date)} actions=${html`<${CountBadge} status=${data.status} />`} />
    ${data.attendance_required ? html`<${Alert} kind="warning">Absen masuk dulu sebelum menghitung stok.${session.config.karyawan_url ? html` <a href=${session.config.karyawan_url}><b>Buka absen</b></a>` : null}<//>` : null}
    ${data.status === 'rejected' ? html`<${Alert} kind="danger"><b>${data.reviewed_by_name || 'Admin'} minta hitung ulang:</b> ${data.review_note || ''}<//>` : null}
    ${data.status === 'submitted' ? html`<${Alert} kind="info">Sudah dikirim ${data.submitted_by_name} jam ${timeOnly(data.submitted_at)}. Tinggal menunggu Admin.<//>` : null}
    ${data.status === 'approved' ? html`<${Alert} kind="success">Sudah disetujui ${data.reviewed_by_name || 'Admin'}. Terima kasih!<//>` : null}
    ${data.lines.length === 0 ? html`<${Empty} icon="box" title="Tidak ada yang perlu dihitung hari ini">${can('items.manage') ? html`<a class="btn" href="#/daftar-hitung">Pilih bahan yang dihitung</a>` : 'Besok cek lagi.'}<//>` : html`
      ${edit ? html`<div class="progress-line"><div class="bar"><span style=${`width:${Math.round((data.progress.done / Math.max(1, data.progress.total)) * 100)}%`} /></div>
        <span class="subtle">${data.progress.done} dari ${data.progress.total} bahan sudah dihitung. Tulis jumlah yang benar-benar ada.</span></div>` : null}
      <div class="stack-sm">${data.lines.map((l) => html`<${CountLine} key=${l.item_id + (edit ? '' : ':' + l.physical_qty)} date=${data.business_date} line=${l} uploads=${uploads.filter((j) => j.meta.item === l.item_id)} editable=${edit} missing=${miss[l.item_id]} onChanged=${() => { setMissing(null); return reload(); }} onView=${(src, title) => setView({ src, title })} />`)}</div>`}
    ${edit && data.lines.length ? html`
      <${Field} label="Catatan untuk Admin (boleh kosong)"><${Textarea} value=${note} onInput=${setNote} rows="2" maxlength="1000" /><//>
      <${DraftNote} draft=${draft} />
      <div class="sticky-foot">
        <${UploadNote} jobs=${uploads} />
        ${left && !gate.wait ? html`<span class="subtle" style="text-align:center">${left} bahan belum dihitung</span>` : null}
        <${Button} kind="primary" size="lg" block icon="send" disabled=${gate.wait} onClick=${submit}>${gate.label || (data.status === 'rejected' ? 'Kirim ulang' : 'Kirim hitungan')}<//>
      </div>` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  </div>`;
}

// ------------------------------------------------------------------ history & review

export function CountList() {
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('30', () => setPage(1));
  const { data, error, reload } = useApi('counts', { ...range, page });
  return html`<div class="stack">
    <${PageHead} back="#/periksa" title="Riwayat Hitung Stok" />
    <div class="filters">${rangeSelect}</div>
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="box" title="Belum ada hitungan stok" />` : html`
      <ul class="list card">${data.items.map((r) => html`<li key=${r.id}><a class="list-item top" href=${'#/periksa/hitung/' + r.id}>
        <div class="grow"><div class="title">${longDate(r.business_date)}</div>
          <div class="meta">${r.lines} bahan${r.submitted_by_name ? ' · ' + r.submitted_by_name : ''}</div>
          <div class="row-wrap" style="margin-top:4px;gap:6px"><${CountBadge} status=${r.status} />${r.with_difference ? html`<${Badge} kind="warning" plain>${r.with_difference} berbeda<//>` : null}</div></div>
        <${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

export function CountReview({ params }) {
  const { data, error, loading, reload } = useApi('counts/' + params.id);
  const [choice, setChoice] = useState({});
  const [view, setView] = useState(null);
  const [sheet, setSheet] = useState(null);
  const [same, setSame] = useState(false);
  if (loading && !data) return html`<${Loading} rows=${5} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const review = can('stock.review') && data.status === 'submitted';
  const differs = (l) => l.difference !== null && Number(l.difference) !== 0;
  const diffs = data.lines.filter(differs);
  const equal = data.lines.filter((l) => !differs(l));
  const act = (l) => choice[l.line_id] || 'adjust';
  const row = (l) => html`<div class=${'line' + (differs(l) ? ' bad' : ' good')} key=${l.line_id}>
    <div class="between"><b class="nm">${l.name}</b>${l.condition !== 'ok' ? html`<${Badge} kind="warning" plain>${COND[l.condition]}<//>` : null}</div>
    <div class="cmp">
      <span>Di sistem<b><${Qty} value=${l.system_qty ?? '0'} unit=${l.unit} /></b></span>
      <span>Dihitung<b><${Qty} value=${l.physical_qty ?? '0'} unit=${l.unit} /></b></span>
      <span>Selisih<b>${differs(l) ? html`<${Qty} value=${l.difference} unit=${l.unit} signed />` : 'Tidak ada'}</b></span>
    </div>
    ${l.note ? html`<span class="subtle">Catatan: ${l.note}</span>` : null}
    <${PhotoRow} photos=${l.photos} onView=${(u) => setView({ src: u, title: l.name })} />
    ${review && differs(l) ? html`<${Segmented} label=${'Tindakan ' + l.name} value=${act(l)} onChange=${(v) => setChoice({ ...choice, [l.line_id]: v })} options=${[{ value: 'adjust', label: 'Ikuti hitungan' }, { value: 'ignore', label: 'Biarkan' }]} />` : null}
    ${!review && l.decision !== 'pending' && differs(l) ? html`<span class="subtle">${l.decision === 'adjusted' ? 'Stok diubah ' + (l.adjusted_qty !== null ? qty(l.adjusted_qty) + ' ' + l.unit : '') : 'Stok tidak diubah'}</span>` : null}
  </div>`;
  const n = diffs.filter((l) => act(l) === 'adjust').length;
  return html`<div class="stack">
    <${PageHead} back=${can('stock.review') ? '#/periksa' : '#/hitung'} title="Hitungan Stok" subtitle=${longDate(data.business_date) + (data.submitted_by_name ? ' · ' + data.submitted_by_name : '')} actions=${html`<${CountBadge} status=${data.status} />`} />
    ${data.status === 'approved' || data.status === 'rejected' ? html`<${Alert} kind=${data.status === 'approved' ? 'success' : 'danger'}>${data.status === 'approved' ? 'Disetujui' : 'Diminta hitung ulang oleh'} ${data.reviewed_by_name} · ${dateTime(data.reviewed_at)}.${data.review_note ? ' ' + data.review_note : ''}<//>` : null}
    ${data.note ? html`<p class="muted">Catatan karyawan: ${data.note}</p>` : null}
    ${review ? html`<${Alert} kind=${diffs.length ? 'warning' : 'success'}>${diffs.length ? `${diffs.length} dari ${data.lines.length} bahan berbeda dengan sistem.` : 'Semua hitungan sama dengan sistem.'}<//>` : null}
    <div class="stack-sm">${diffs.map(row)}</div>
    ${equal.length ? html`<button type="button" class="link-btn" aria-expanded=${same} onClick=${() => setSame(!same)}><${Icon} name=${same ? 'up' : 'down'} size="16" class="" /> ${equal.length} bahan tanpa selisih</button>
      ${same || !diffs.length ? html`<div class="stack-sm">${equal.map(row)}</div>` : null}` : null}
    ${review ? html`<div class="sticky-foot"><div class="row" style="gap:8px">
      <${Button} size="lg" icon="undo" onClick=${() => setSheet('reject')}>Hitung ulang<//>
      <${Button} kind="primary" size="lg" class="grow" icon="check" onClick=${() => setSheet('approve')}>Setujui<//>
    </div></div>` : null}
    ${sheet === 'approve' ? html`<${ConfirmSheet} title="Setujui hitungan stok?" reason reasonLabel="Catatan (boleh kosong)" message=${n ? `Stok ${n} bahan di Inventory diubah mengikuti hitungan ini.` : 'Stok di Inventory tidak berubah.'} confirmLabel="Setujui" onClose=${() => setSheet(null)}
      onConfirm=${async (note) => { await api(`counts/${data.id}/approve`, { method: 'POST', body: { note: note || null, lines: Object.entries(choice).map(([line_id, action]) => ({ line_id: Number(line_id), action })) } }); toast('Hitungan stok disetujui.', 'success'); reload(); }} />` : null}
    ${sheet === 'reject' ? html`<${ConfirmSheet} title="Minta hitung ulang?" message="Karyawan menghitung lagi lalu mengirim ulang. Stok tidak berubah." reason reasonRequired reasonLabel="Apa yang perlu dihitung ulang?" confirmLabel="Minta hitung ulang" onClose=${() => setSheet(null)}
      onConfirm=${async (note) => { await api(`counts/${data.id}/reject`, { method: 'POST', body: { note } }); toast('Karyawan diminta hitung ulang.', 'success'); reload(); }} />` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  </div>`;
}
