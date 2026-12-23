// Goods that arrive: compare them with the order, line by line; Admin approves and Inventory books the stock.
import { html, useState, useApi, api, toast, can, session, dateOnly, dateTime, timeOnly, normalizeDecimal, qty } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Textarea, Badge, PageHead, PhotoViewer, DecimalInput, Sheet, ConfirmSheet, Pager, SubNav, MoreMenu, Qty } from '../ui.js';
import { DraftNote, useDraft, Fold } from '../kit.js';
import { UploadNote, uploadGate, usePagePhotos } from '../upload.js';
import { OrderBadge, PhotoButton, PhotoRow, photoStamp, plainQty, longDate, useRange } from '../stk.js';

const orderKind = (t) => (t === 'request_order' ? 'Rencana belanja' : 'Pembelian');

// ------------------------------------------------------------------ lists

const Tabs = ({ on }) => html`<${SubNav} items=${[{ href: '#/barang', label: 'Ditunggu', on: on === 'open' }, { href: '#/barang?lihat=riwayat', label: 'Riwayat', on: on === 'log' }]} />`;

function Waiting() {
  const { data, error, reload } = useApi('orders');
  const [busy, setBusy] = useState(null);
  const open = async (o) => {
    if (o.delivery_id) { location.hash = '#/barang/' + o.delivery_id; return; }
    const key = o.source_type + o.source_id;
    setBusy(key);
    try {
      const d = await api('deliveries', { method: 'POST', body: { source_type: o.source_type, source_id: o.source_id } });
      location.hash = '#/barang/' + d.id;
    } catch (e) { toast(e.message, 'error'); setBusy(null); reload(); }
  };
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!data) return html`<${Loading} />`;
  if (!data.items.length) return html`<${Empty} icon="truck" title="Tidak ada barang yang ditunggu">Pesanan dari Inventory muncul di sini.<//>`;
  return html`<ul class="list card">${data.items.map((o) => html`<li key=${o.source_type + o.source_id}><button class="list-item top" disabled=${busy !== null} onClick=${() => open(o)}>
    <span class="dot"><${Icon} name="truck" /></span>
    <div class="grow">
      <div class="title">${o.supplier || 'Tanpa nama toko'}</div>
      <div class="meta">${o.items.join(', ')}${o.item_count > o.items.length ? `, +${o.item_count - o.items.length} lagi` : ''}</div>
      <div class="row-wrap" style="margin-top:4px;gap:6px"><${OrderBadge} status=${o.state} /><span class="subtle">${dateOnly(o.date)}${o.partial ? ' · sisa kiriman lalu' : ''}${o.checked_by_name ? ' · ' + o.checked_by_name : ''}</span></div>
    </div>${busy === o.source_type + o.source_id ? html`<span class="spinner" />` : html`<${Icon} name="chevR" class="chev" />`}
  </button></li>`)}</ul>`;
}

function History() {
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('30', () => setPage(1));
  const { data, error, reload } = useApi('deliveries', { ...range, page });
  return html`<div class="filters">${rangeSelect}</div>
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="truck" title="Belum ada pengecekan" />` : html`
      <ul class="list card">${data.items.map((d) => html`<li key=${d.id}><a class="list-item top" href=${'#/barang/' + d.id}>
        <div class="grow"><div class="title">${d.supplier || d.source_no}</div>
          <div class="meta">${longDate(d.date)} · ${d.lines} barang${d.submitted_by_name ? ' · ' + d.submitted_by_name : ''}</div>
          <div class="row-wrap" style="margin-top:4px;gap:6px"><${OrderBadge} status=${d.status} />${d.problems ? html`<${Badge} kind="warning" plain>${d.problems} bermasalah<//>` : null}</div></div>
        <${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}`;
}

export function Orders({ query }) {
  const log = query.lihat === 'riwayat';
  return html`<div class="stack">
    <${PageHead} title="Barang Datang" subtitle=${log ? null : 'Pilih pesanan yang barangnya sudah sampai'} />
    <${Tabs} on=${log ? 'log' : 'open'} />
    ${log ? html`<${History} />` : html`<${Waiting} />`}
  </div>`;
}

// ------------------------------------------------------------------ one check

const PROBLEMS = [
  { value: 'short', icon: 'minus', label: 'Kurang', text: 'Datang, tapi jumlahnya kurang' },
  { value: 'missing', icon: 'x', label: 'Tidak datang', text: 'Barang ini tidak ada sama sekali' },
  { value: 'damaged', icon: 'alert', label: 'Ada yang rusak', text: 'Pecah, basi, bocor, atau kedaluwarsa' },
  { value: 'more', icon: 'plus', label: 'Lebih', text: 'Datang lebih banyak dari pesanan' },
];

/** Where the photos of a check go: to one item, or to the check as a whole (line = null). */
const photoTo = (d, line) => ({ group: 'barang-' + d.id, meta: { line }, path: `deliveries/${d.id}/${line ? `lines/${line}/` : ''}photos`, remove: (id) => `deliveries/${d.id}/photos/${id}` });

function ProblemSheet({ d, line, uploads, onClose, onSaved }) {
  const bad = ['short', 'missing', 'damaged', 'more'].includes(line.result);
  const [f, setF] = useState({ result: bad ? line.result : '', received: bad ? plainQty(line.received_qty) : '', rejected: line.result === 'damaged' ? plainQty(line.rejected_qty) : '', note: line.note || '' });
  const have = line.photos.length + uploads.length;
  const [view, setView] = useState(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const set = (patch) => { setErr(null); setF({ ...f, ...patch }); };
  const needPhoto = f.result === 'damaged' && d.rules.problem_photo;
  const save = async () => {
    const body = { result: f.result, received_qty: normalizeDecimal(f.received), rejected_qty: f.result === 'damaged' ? normalizeDecimal(f.rejected) : null, note: f.note.trim() || null };
    if (needPhoto && !have) { setErr({ fields: { photo: 'Foto dulu barang yang rusak.' } }); return; }
    setBusy(true);
    setErr(null);
    try { await api(`deliveries/${d.id}/lines/${line.id}`, { method: 'POST', body }); await onSaved(); onClose(); } catch (e) { setErr(e); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title=${line.name} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!f.result} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <p class="ask">Dipesan <b><${Qty} value=${line.ordered_qty} unit=${line.unit} /></b>. Apa masalahnya?</p>
      <div class="opts" role="radiogroup" aria-label="Masalah">${PROBLEMS.map((p) => html`<button type="button" role="radio" aria-checked=${f.result === p.value} class=${'opt' + (f.result === p.value ? ' on' : '')} onClick=${() => set({ result: p.value })}>
        <${Icon} name=${p.icon} /><span><b>${p.label}</b><small>${p.text}</small></span></button>`)}</div>
      ${f.result && f.result !== 'missing' ? html`<${Field} label=${f.result === 'damaged' ? 'Berapa yang bagus?' : 'Berapa yang datang?'} error=${fe.received_qty}>
        <div class="input-group big"><${DecimalInput} value=${f.received} onInput=${(v) => set({ received: v })} placeholder="0" /><span class="addon">${line.unit}</span></div><//>` : null}
      ${f.result === 'damaged' ? html`<${Field} label="Berapa yang rusak?" error=${fe.rejected_qty}>
        <div class="input-group big"><${DecimalInput} value=${f.rejected} onInput=${(v) => set({ rejected: v })} placeholder="0" /><span class="addon">${line.unit}</span></div><//>` : null}
      ${f.result && f.result !== 'missing' ? html`<div class="stack-sm">
        <${PhotoButton} block kind=${needPhoto && !have ? 'primary' : ''} label=${have ? 'Tambah foto' : needPhoto ? 'Foto barang yang rusak (wajib)' : 'Foto barang (boleh dilewati)'} title=${line.name} stamp=${photoStamp('Barang datang ' + d.number, line.name)}
          to=${photoTo(d, line.id)} onTaken=${() => setErr(null)} />
        <${PhotoRow} photos=${line.photos} uploads=${uploads} onRemoved=${onSaved} onView=${setView} onRemove=${async (p) => { try { await api(`deliveries/${d.id}/photos/${p.id}`, { method: 'DELETE' }); await onSaved(); } catch (e) { toast(e.message, 'error'); } }} />
        ${fe.photo ? html`<div class="error-line">${fe.photo}</div>` : null}</div>` : null}
      ${f.result ? html`<${Field} label="Catatan (boleh kosong)" error=${fe.note}><${Textarea} value=${f.note} onInput=${(v) => set({ note: v })} rows="2" maxlength="255" /><//>` : null}
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
    ${view ? html`<${PhotoViewer} src=${view} title=${line.name} onClose=${() => setView(null)} />` : null}
  <//>`;
}

/** Says in one sentence what was found for a line. */
function lineText(l) {
  const u = ' ' + l.unit;
  if (l.result === 'ok') return 'Datang lengkap';
  if (l.result === 'missing') return 'Tidak datang';
  if (l.result === 'short') return `Datang ${qty(l.received_qty)}${u}, kurang ${qty(l.short_qty)}${u}`;
  if (l.result === 'damaged') return `${qty(l.received_qty)}${u} bagus, ${qty(l.rejected_qty)}${u} rusak`;
  if (l.result === 'more') return `Datang ${qty(l.received_qty)}${u}, lebih dari pesanan`;
  return null;
}

function Line({ d, line: l, uploads, editable, missing, onProblem, onSaved, onView }) {
  const [busy, setBusy] = useState(false);
  const ok = async () => {
    setBusy(true);
    try { await api(`deliveries/${d.id}/lines/${l.id}`, { method: 'POST', body: { result: 'ok' } }); await onSaved(); } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  const state = l.result === 'pending' ? '' : l.result === 'ok' ? ' good' : ' bad';
  return html`<div class=${'line' + state + (missing ? ' missing' : '')} id=${'line-' + l.id}>
    <div class="row" style="align-items:flex-start">
      <div class="grow"><b class="nm">${l.name}</b><span class="want">Dipesan <b><${Qty} value=${l.ordered_qty} unit=${l.unit} /></b></span></div>
      ${l.result !== 'pending' ? html`<${Icon} name=${l.result === 'ok' ? 'checkCircle' : 'alert'} class="icon st" />` : null}
    </div>
    ${l.result !== 'pending' ? html`<div class="between"><span class="found">${lineText(l)}</span>${editable ? html`<button type="button" class="link" disabled=${busy} onClick=${onProblem}>Ubah</button>` : null}</div>` : null}
    ${l.note ? html`<span class="subtle">Catatan: ${l.note}</span>` : null}
    ${l.posted_qty !== null && Number(l.posted_qty) !== Number(l.received_qty) ? html`<span class="subtle">Masuk stok: <${Qty} value=${l.posted_qty} unit=${l.unit} /></span>` : null}
    <${PhotoRow} photos=${l.photos} uploads=${uploads} onRemoved=${onSaved} onView=${(u) => onView(u, l.name)} />
    ${editable && l.result === 'pending' ? html`<div class="two">
      <${Button} kind="success" icon="check" loading=${busy} onClick=${ok}>Sesuai<//>
      <${Button} icon="alert" disabled=${busy} onClick=${onProblem}>Ada masalah<//></div>` : null}
    ${editable && l.result !== 'pending' && l.result !== 'ok' ? html`<button type="button" class="link-btn" disabled=${busy} onClick=${ok}>Ternyata sesuai</button>` : null}
    ${missing ? html`<div class="error-line"><${Icon} name="alert" size="14" class="" /> ${missing.reason}</div>` : null}
  </div>`;
}

const STOCK_TEXT = { received: 'Barang sudah masuk stok Inventory', already: 'Barangnya sudah pernah diterima di Inventory, stok tidak ditambah lagi', none: 'Tidak ada barang yang masuk stok' };

export function DeliveryPage({ params }) {
  const { data: d, error, loading, reload } = useApi('deliveries/' + params.id);
  const [problem, setProblem] = useState(null);
  const [view, setView] = useState(null);
  const [missing, setMissing] = useState(null);
  const [sheet, setSheet] = useState(null);
  const [f, setF, draft] = useDraft('barang-' + params.id, { note: '', extra: '' });
  const uploads = usePagePhotos('barang-' + params.id, d ? [...d.photos, ...d.lines.flatMap((l) => l.photos)].map((p) => p.id) : [], reload);
  const gate = uploadGate(uploads);
  const coming = (line) => uploads.filter((j) => j.meta.line === line);
  if (loading && !d) return html`<${Loading} rows=${5} />`;
  if (error && !d) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const edit = d.can.edit;
  const left = d.progress.total - d.progress.done;
  const miss = Object.fromEntries((missing || []).map((m) => [m.line_id, m]));
  const show = (src, title) => setView({ src, title });
  const saved = () => { setMissing(null); return reload(); };
  const problems = d.lines.filter((l) => !['ok', 'pending'].includes(l.result)).length;

  const submit = async () => {
    try {
      await api(`deliveries/${d.id}/submit`, { method: 'POST', body: { note: f.note.trim() || null, extra_items: f.extra.trim() || null } });
      draft.clear();
      toast('Hasil cek terkirim ke Admin.', 'success');
      location.hash = '#/barang';
    } catch (e) {
      if (e.code === 'report_incomplete') {
        const m = e.details.missing || [];
        setMissing(m);
        document.getElementById(m[0]?.line_id ? 'line-' + m[0].line_id : 'foto-barang')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        toast(m[0] ? `${m[0].title}: ${m[0].reason}.` : e.message, 'error');
      } else { toast(e.message, 'error'); reload(); }
    }
  };
  const allOk = async () => { try { await api(`deliveries/${d.id}/all-ok`, { method: 'POST' }); await saved(); } catch (e) { toast(e.message, 'error'); } };
  const approve = async (note, confirmDuplicate = false) => {
    try {
      const r = await api(`deliveries/${d.id}/approve`, { method: 'POST', body: { note: note || null, confirm_duplicate: confirmDuplicate } });
      toast(STOCK_TEXT[r.stock_result] ? STOCK_TEXT[r.stock_result] + '.' : 'Disetujui.', 'success');
      reload();
    } catch (e) {
      if (e.code === 'purchase_needed') { setTimeout(() => setSheet({ t: 'purchase', id: e.details.request_order_id }), 0); return; }
      if (e.code === 'duplicate_invoice') { setTimeout(() => setSheet({ t: 'duplicate', message: e.message, note }), 0); return; }
      throw e;
    }
  };

  return html`<div class="stack">
    <${PageHead} back="#/barang" title=${d.supplier || 'Barang datang'} subtitle=${`${orderKind(d.source_type)} ${d.source_no} · ${dateOnly(d.date)}`} actions=${html`<${OrderBadge} status=${d.status} />`} />
    ${d.status === 'rejected' ? html`<${Alert} kind="danger"><b>${d.reviewed_by_name} minta cek ulang:</b> ${d.review_note}<//>` : null}
    ${d.status === 'submitted' && !d.can.review ? html`<${Alert} kind="info">Sudah dikirim ${d.submitted_by_name} jam ${timeOnly(d.submitted_at)}. Tinggal menunggu Admin.<//>` : null}
    ${d.status === 'approved' ? html`<${Alert} kind="success">Disetujui ${d.reviewed_by_name}. ${STOCK_TEXT[d.stock_result] || ''}${d.receiving_no ? ` (${d.receiving_no})` : ''}.${d.review_note ? ' Catatan: ' + d.review_note : ''}<//>` : null}
    ${d.can.review ? html`<${Alert} kind=${problems ? 'warning' : 'info'}>Dicek ${d.submitted_by_name} · ${dateTime(d.submitted_at)}. ${problems ? `${problems} barang bermasalah.` : 'Semua barang sesuai pesanan.'} Kalau disetujui, barang yang datang langsung masuk stok Inventory.<//>` : null}
    ${edit ? html`<div class="progress-line"><div class="bar"><span style=${`width:${Math.round((d.progress.done / Math.max(1, d.progress.total)) * 100)}%`} /></div>
      <div class="between"><span class="subtle">${d.progress.done} dari ${d.progress.total} barang dicek</span>${left > 1 ? html`<button type="button" class="link" onClick=${() => setSheet({ t: 'all' })}>Semua sesuai</button>` : null}</div></div>` : null}

    <div class="stack-sm">${d.lines.map((l) => html`<${Line} key=${l.id} d=${d} line=${l} uploads=${coming(l.id)} editable=${edit} missing=${miss[l.id]} onSaved=${saved} onProblem=${() => setProblem(l)} onView=${show} />`)}</div>

    ${edit || d.photos.length ? html`<section class=${'card card-pad stack-sm' + (miss[null] ? ' need' : '')} id="foto-barang">
      <b>Foto barang atau nota</b>
      ${edit ? html`<span class="subtle">${d.rules.photo ? 'Wajib minimal 1 foto.' : 'Boleh dilewati.'} Foto semua barang yang datang, lalu notanya.</span>` : null}
      <${PhotoRow} photos=${d.photos} uploads=${coming(null)} onRemoved=${saved} onView=${(u) => show(u, 'Foto barang')} onRemove=${edit ? async (p) => { try { await api(`deliveries/${d.id}/photos/${p.id}`, { method: 'DELETE' }); await reload(); } catch (e) { toast(e.message, 'error'); } } : null} />
      ${edit ? html`<${PhotoButton} block kind=${d.photos.length || coming(null).length ? '' : 'primary'} label=${d.photos.length || coming(null).length ? 'Tambah foto' : 'Ambil foto'} title="Foto barang atau nota" stamp=${photoStamp('Barang datang ' + d.number, d.supplier)}
        to=${photoTo(d, null)} onTaken=${() => setMissing(null)} />` : null}
      ${miss[null] ? html`<div class="error-line">${miss[null].reason}</div>` : null}
    </section>` : null}

    ${edit ? html`<${Fold} icon="edit" title="Catatan dan barang lain" hint="Isi kalau ada barang yang tidak dipesan" open=${!!draft.restoredAt}><div class="stack">
        <${DraftNote} draft=${draft} />
        <${Field} label="Ada barang yang tidak dipesan?"><${Textarea} value=${f.extra} onInput=${(v) => setF({ ...f, extra: v })} rows="2" maxlength="500" placeholder="Tulis nama dan jumlahnya" /><//>
        <${Field} label="Catatan untuk Admin"><${Textarea} value=${f.note} onInput=${(v) => setF({ ...f, note: v })} rows="2" maxlength="1000" /><//>
      </div><//>
      <div class="sticky-foot">
        <${UploadNote} jobs=${uploads} />
        ${left && !gate.wait ? html`<span class="subtle" style="text-align:center">${left} barang belum dicek</span>` : null}
        <div class="row" style="gap:8px">${d.can.cancel ? html`<${MoreMenu} iconOnly label="Pilihan lain" items=${[{ label: 'Batalkan pengecekan ini', icon: 'trash', danger: true, onClick: () => setSheet({ t: 'cancel' }) }]} />` : null}
        <${Button} kind="primary" size="lg" class="grow" icon="send" disabled=${gate.wait} onClick=${submit}>${gate.label || 'Kirim hasil cek'}<//></div>
      </div>`
    : html`${d.extra_items ? html`<div class="line bad"><b>Barang yang tidak dipesan</b><span>${d.extra_items}</span></div>` : null}${d.note ? html`<p class="muted">Catatan: ${d.note}</p>` : null}`}

    ${d.can.review ? html`<div class="sticky-foot"><div class="row" style="gap:8px">
      <${MoreMenu} iconOnly label="Pilihan lain" items=${[{ label: 'Batalkan pengecekan ini', icon: 'trash', danger: true, onClick: () => setSheet({ t: 'cancel' }) }]} />
      <${Button} size="lg" icon="undo" onClick=${() => setSheet({ t: 'reject' })}>Cek ulang<//>
      <${Button} kind="primary" size="lg" class="grow" icon="check" onClick=${() => setSheet({ t: 'approve' })}>Setujui<//>
    </div></div>` : null}

    ${problem ? html`<${ProblemSheet} d=${d} line=${d.lines.find((l) => l.id === problem.id) || problem} uploads=${coming(problem.id)} onClose=${() => setProblem(null)} onSaved=${saved} />` : null}
    ${sheet?.t === 'all' ? html`<${ConfirmSheet} title=${`Tandai ${left} barang sesuai?`} message="Hanya kalau Anda sudah menghitung semuanya dan jumlahnya sama dengan pesanan." confirmLabel="Ya, semua sesuai" onClose=${() => setSheet(null)} onConfirm=${allOk} />` : null}
    ${sheet?.t === 'cancel' ? html`<${ConfirmSheet} title="Batalkan pengecekan?" message="Hasil cek ini tidak dipakai. Pesanannya kembali ke daftar barang yang ditunggu." kind="danger" confirmLabel="Batalkan" onClose=${() => setSheet(null)}
      onConfirm=${async () => { await api(`deliveries/${d.id}/cancel`, { method: 'POST' }); draft.clear(); toast('Pengecekan dibatalkan.', 'success'); location.hash = '#/barang'; }} />` : null}
    ${sheet?.t === 'approve' ? html`<${ConfirmSheet} title="Setujui barang datang?" message=${problems ? 'Barang yang benar-benar datang masuk stok. Yang kurang tetap ditunggu di pesanan ini.' : 'Semua barang masuk stok Inventory.'} reason reasonLabel="Catatan (boleh kosong)" confirmLabel="Setujui"
      onClose=${() => setSheet(null)} onConfirm=${(note) => approve(note)} />` : null}
    ${sheet?.t === 'duplicate' ? html`<${ConfirmSheet} title="Nota ini sepertinya sudah pernah dicatat" message=${sheet.message} confirmLabel="Tetap setujui" onClose=${() => setSheet(null)} onConfirm=${() => approve(sheet.note, true)} />` : null}
    ${sheet?.t === 'reject' ? html`<${ConfirmSheet} title="Minta cek ulang?" message="Karyawan akan mengecek lagi. Stok tidak berubah." reason reasonRequired reasonLabel="Apa yang perlu dicek ulang?" confirmLabel="Minta cek ulang" onClose=${() => setSheet(null)}
      onConfirm=${async (note) => { await api(`deliveries/${d.id}/reject`, { method: 'POST', body: { note } }); toast('Karyawan diminta cek ulang.', 'success'); reload(); }} />` : null}
    ${sheet?.t === 'purchase' ? html`<${Sheet} title="Pembeliannya belum dicatat" onClose=${() => setSheet(null)} footer=${html`<${Button} onClick=${() => setSheet(null)}>Nanti saja<//>${session.config.inventory_url ? html`<a class="btn btn-primary" href=${`${session.config.inventory_url}/#/beli/baru?ro=${sheet.id}`}>Catat pembelian</a>` : null}`}>
      <p>Pesanan ini baru berupa rencana belanja. Catat dulu harga dan notanya di Inventory, lalu kembali ke sini dan tekan Setujui.</p><//>` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  </div>`;
}

export const canReview = () => can('stock.review');
