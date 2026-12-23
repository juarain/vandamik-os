// "Lapor Stok": one problem, one photo, done. Admin marks it as handled.
import { html, useState, useEffect, useRef, useApi, api, toast, can, uid, dateTime, dateOnly, normalizeDecimal, rupiah, allOutlets } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Input, Textarea, MoneyInput, PageHead, Photo, PhotoViewer, DecimalInput, Sheet, ConfirmSheet, Pager, Select, PickerSheet, Qty, Badge, MoreMenu, outletLabel } from '../ui.js';
import { CameraScreen, DraftNote, useDraft } from '../kit.js';
import { addUpload, forgetUploads, removeUpload, uploadGate, useUploads, UploadTile } from '../upload.js';
import { ReportBadge, photoForm, photoStamp, plainQty } from '../stk.js';

const KINDS = [
  { value: 'empty', icon: 'x', label: 'Habis', text: 'Sudah tidak ada' },
  { value: 'low', icon: 'down', label: 'Hampir habis', text: 'Tinggal sedikit' },
  { value: 'damaged', icon: 'alert', label: 'Rusak', text: 'Pecah, basi, bocor' },
  { value: 'other', icon: 'edit', label: 'Lainnya', text: 'Tulis di catatan' },
];
const TONE = { empty: 'danger', low: 'warning', damaged: 'danger', other: '' };

/** Which goods: a raw material from Inventory (with its own unit), or a written name with a unit from the list. */
function GoodsField({ f, set, items, fe, label }) {
  const [pick, setPick] = useState(false);
  return html`<div class="field"><label>${label}</label>
    ${f.custom ? html`<${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="120" placeholder="Tulis nama barang" /><button type="button" class="link-btn" onClick=${() => set({ custom: false, name: '', unit: '' })}>Pilih dari daftar</button>`
      : html`<button type="button" class="pick" disabled=${!items.data} onClick=${() => setPick(true)}><span class="grow">${f.item ? html`<b>${f.item.name}</b>` : 'Pilih barang'}</span>${items.loading && !items.data ? html`<span class="spinner" />` : html`<${Icon} name="chevR" class="chev" />`}</button>
        ${items.error && !items.data ? html`<div class="error">Daftar barang belum bisa dibuka. <button type="button" class="link" onClick=${items.reload}>Coba lagi</button></div>` : null}
        ${f.item ? null : html`<button type="button" class="link-btn" onClick=${() => set({ custom: true, item: null })}>Barangnya tidak ada di daftar</button>`}`}
    ${fe.item_name || fe.inventory_item_id ? html`<div class="error">${fe.item_name || fe.inventory_item_id}</div>` : null}
    ${pick ? html`<${PickerSheet} title="Pilih barang" placeholder="Cari nama barang" onClose=${() => setPick(false)} items=${items.data.items.map((i) => ({ ...i, label: i.name, meta: [i.category, i.unit].filter(Boolean).join(' · ') }))}
      onPick=${(i) => { setPick(false); set({ item: { id: i.id, name: i.name, unit: i.unit }, name: '', unit: '' }); }} />` : null}
  </div>`;
}

function QtyField({ f, set, items, fe, label }) {
  return html`<${Field} label=${label} error=${fe.qty || fe.unit_code}>
    <div class=${f.custom ? 'qty-unit' : 'input-group'}><${DecimalInput} value=${f.qty} onInput=${(v) => set({ qty: v })} placeholder="0" aria-label=${label} />
      ${f.custom ? html`<${Select} aria-label="Satuan" value=${f.unit} onChange=${(v) => set({ unit: v })} placeholder="Satuan" options=${(items.data?.units || []).map((u) => ({ value: u, label: u }))} />` : f.item ? html`<span class="addon">${f.item.unit}</span>` : null}</div><//>`;
}

const goodsBody = (f) => ({ inventory_item_id: f.item?.id || null, item_name: f.item ? null : f.name.trim(), unit_code: f.item ? null : f.unit || null, qty: normalizeDecimal(f.qty) });
function goodsErrors(f, damaged) {
  const e = {};
  if (!f.item && !f.name.trim()) e.item_name = 'Pilih barangnya.';
  if (damaged && !(Number(normalizeDecimal(f.qty)) > 0)) e.qty = 'Isi jumlah yang rusak.';
  else if (damaged && f.custom && !f.unit) e.unit_code = 'Pilih satuannya.';
  return e;
}

function ReportSheet({ onClose, onDone }) {
  const [f, setF, draft] = useDraft('lapor-stok-2', () => ({ kind: '', item: null, custom: false, name: '', unit: '', qty: '', note: '', key: uid() }));
  const items = useApi('items');
  // The photo is sent while the rest of the form is being filled in; the report only refers to it.
  const group = 'lapor-' + f.key;
  const shot = useUploads(group)[0] || null;
  const gate = uploadGate(shot && shot.state !== 'done' ? [shot] : []);
  const [cam, setCam] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const last = useRef(null);
  last.current = shot;
  useEffect(() => () => { if (last.current) removeUpload(last.current); }, []);
  const take = async (file, info) => {
    setErr(null);
    if (last.current) removeUpload(last.current);
    addUpload({
      group, file, send: (j, net) => api('uploads', { method: 'POST', form: photoForm(file, info, { upload_key: j.key }), ...net }),
      discard: (r) => api('uploads/' + r.id, { method: 'DELETE' }), photo: (r) => r.url,
    });
  };
  const set = (patch) => { setErr(null); setF({ ...f, ...patch }); };
  const send = async () => {
    const e = goodsErrors(f, f.kind === 'damaged');
    if (!f.kind) e.kind = 'Pilih dulu masalahnya.';
    if (f.kind === 'other' && !f.note.trim()) e.note = 'Tulis apa yang terjadi.';
    if (Object.keys(e).length) { setErr({ fields: e }); return; }
    setBusy(true);
    setErr(null);
    try {
      await api('reports', { method: 'POST', body: {
        kind: f.kind, ...goodsBody(f), ...(f.kind === 'empty' || f.kind === 'other' ? { qty: null, unit_code: null } : {}), note: f.note.trim() || null, request_key: f.key, photo_id: shot?.result?.id ?? null,
      } });
      last.current = null; // it belongs to the report now
      forgetUploads((j) => j.group === group);
      draft.reset();
      toast('Laporan terkirim ke Admin.', 'success');
      onDone();
      onClose();
    } catch (x) { setErr(x); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title="Lapor stok" onClose=${busy ? null : onClose} guard=${!!shot} footer=${html`<${Button} kind="primary" size="lg" block icon="send" loading=${busy} disabled=${gate.wait} onClick=${send}>${gate.label || 'Kirim laporan'}<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <div class="field"><label>1. Apa masalahnya?</label>
        <div class="opts two-col" role="radiogroup" aria-label="Masalah">${KINDS.map((k) => html`<button type="button" role="radio" aria-checked=${f.kind === k.value} class=${'opt' + (f.kind === k.value ? ' on' : '')} onClick=${() => set({ kind: k.value })}><${Icon} name=${k.icon} /><span><b>${k.label}</b><small>${k.text}</small></span></button>`)}</div>
        ${fe.kind ? html`<div class="error">${fe.kind}</div>` : null}</div>
      <${GoodsField} label="2. Barang apa?" f=${f} set=${set} items=${items} fe=${fe} />
      ${f.kind === 'damaged' ? html`<${QtyField} label="3. Berapa yang rusak?" f=${f} set=${set} items=${items} fe=${fe} />` : f.kind === 'low' ? html`<${QtyField} label="Sisa berapa? (boleh kosong)" f=${f} set=${set} items=${items} fe=${fe} />` : null}
      <div class="field"><label>${f.kind === 'damaged' ? '4' : '3'}. Foto barangnya</label>
        ${shot ? html`<div class="row" style="gap:12px"><div class="photo-row"><${UploadTile} job=${shot} /></div><${Button} icon="camera" disabled=${busy} onClick=${() => setCam(true)}>Foto ulang<//></div>`
          : html`<${Button} block kind=${f.kind === 'damaged' ? 'primary' : ''} icon="camera" onClick=${() => setCam(true)}>Ambil foto<//>`}
        ${fe.file ? html`<div class="error">${fe.file}</div>` : null}</div>
      <${Field} label=${f.kind === 'other' ? 'Apa yang terjadi?' : 'Catatan (boleh kosong)'} error=${fe.note}><${Textarea} value=${f.note} onInput=${(v) => set({ note: v })} rows="2" maxlength="500" /><//>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : fe.request_key ? html`<${Alert} kind="danger">${fe.request_key}<//>` : null}
    </div>
    ${cam ? html`<${CameraScreen} title="Foto barang" hint="Dekatkan kamera, pastikan terang" stamp=${photoStamp('Lapor stok', f.item?.name || f.name.trim())} onClose=${() => setCam(false)} onDone=${take} />` : null}
  <//>`;
}

/** Correcting a damaged-goods report; Cashflow takes over the new amount by itself. */
function CorrectSheet({ r, onClose, onDone }) {
  const items = useApi('items');
  const [f, setF] = useState({ item: r.item_id ? { id: r.item_id, name: r.item_name, unit: r.unit } : null, custom: !r.item_id, name: r.item_id ? '' : r.item_name, unit: r.item_id ? '' : r.unit || '', qty: plainQty(r.qty), note: r.note || '', reason: '' });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const set = (patch) => { setErr(null); setF((x) => ({ ...x, ...patch })); };
  const save = async () => {
    const e = goodsErrors(f, true);
    if (!f.reason.trim()) e.reason = 'Tulis kenapa dikoreksi.';
    if (Object.keys(e).length) { setErr({ fields: e }); return; }
    setBusy(true);
    try { await api('reports/' + r.id, { method: 'PUT', body: { ...goodsBody(f), note: f.note.trim() || null, reason: f.reason.trim() } }); toast('Laporan dikoreksi.', 'success'); onDone(); onClose(); } catch (x) { setErr(x); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title="Koreksi laporan" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan koreksi<//>`}>
    <div class="stack">
      <${GoodsField} label="Barang" f=${f} set=${set} items=${items} fe=${fe} />
      <${QtyField} label="Jumlah yang rusak" f=${f} set=${set} items=${items} fe=${fe} />
      <${Field} label="Catatan (boleh kosong)"><${Textarea} value=${f.note} onInput=${(v) => set({ note: v })} rows="2" maxlength="500" /><//>
      <${Field} label="Kenapa dikoreksi?" error=${fe.reason}><${Input} value=${f.reason} onInput=${(v) => set({ reason: v })} maxlength="255" placeholder="Misalnya: salah ketik jumlah" /><//>
      <p class="subtle">Angka lama tetap tercatat di riwayat.</p>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

/** Admin: what one unit costs, when the system does not know it. */
function CostSheet({ r, onClose, onDone }) {
  const units = r.waste.units;
  const [price, setPrice] = useState('');
  const [unit, setUnit] = useState(units.some((u) => u.code === r.unit) ? r.unit : units[0]?.code || '');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const factor = Number(units.find((u) => u.code === unit)?.factor || 1);
  const value = Math.round((Number(price || 0) / factor) * Number(r.qty));
  const save = async () => {
    setBusy(true);
    setErr(null);
    try { await api(`reports/${r.id}/cost`, { method: 'POST', body: { price: price || '0', unit } }); toast('Harga tersimpan. Nilainya masuk Cashflow sebagai Food Waste.', 'success'); onDone(); onClose(); } catch (x) { setErr(x); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title=${'Harga ' + r.item_name} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!Number(price)} onClick=${save}>Simpan harga<//>`}>
    <div class="stack">
      <p class="muted">Yang rusak: <b><${Qty} value=${r.qty} unit=${r.unit} /></b></p>
      <div class="grid-2"><${Field} label="Harga" error=${fe.price}><${MoneyInput} value=${price} onInput=${setPrice} placeholder="0" /><//>
        <${Field} label="Per" error=${fe.unit}><${Select} value=${unit} onChange=${setUnit} options=${units.map((u) => ({ value: u.code, label: u.code }))} /><//></div>
      <dl class="kv"><dt>Nilai Food Waste</dt><dd>${Number(price) ? rupiah(value) : '—'}</dd></dl>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

const tone = (r) => (r.status === 'cancelled' ? ' off' : r.status === 'done' ? ' good' : '');

/** List of reports; used on its own page, in the review queue and for one report. */
export function ReportRows({ items, reload }) {
  const [view, setView] = useState(null);
  const [act, setAct] = useState(null); // { t: done | correct | cancel | cost, r }
  const open = (t, r) => setAct({ t, r });
  const close = () => setAct(null);
  return html`<div class="stack-sm">${items.map((r) => html`<div class=${'line' + tone(r)} key=${r.id}>
      <div class="row" style="align-items:flex-start;gap:12px">
        ${r.photos[0] ? html`<${Photo} src=${r.photos[0].url} alt=${'Foto ' + r.item_name} onClick=${() => setView({ src: r.photos[0].url, title: r.item_name })} />` : null}
        <div class="grow stack-sm" style="gap:4px"><b class="nm">${r.item_name}</b>
          <div class="row-wrap" style="gap:6px"><${Badge} kind=${TONE[r.kind]} plain>${r.kind_label}<//>${r.qty !== null ? html`<b><${Qty} value=${r.qty} unit=${r.unit || ''} /></b>` : null}</div>
          ${r.note ? html`<span>${r.note}</span>` : null}
          <span class="subtle">${[r.created_by_name, dateTime(r.created_at), outletLabel(r.outlet_name)].filter(Boolean).join(' · ')}</span>
          ${r.waste && r.status !== 'cancelled' ? (r.waste.value !== null ? html`<span class="subtle">Food Waste <b>${rupiah(r.waste.value)}</b>${r.waste.source_label ? ' · ' + r.waste.source_label : ''}</span>` : r.waste.needs_cost ? html`<${Badge} kind="warning" plain>Harga belum ada, belum masuk Cashflow<//>` : null) : null}
          ${r.corrected_at ? html`<span class="subtle">Dikoreksi ${r.corrected_by_name}: ${r.correct_reason}</span>` : null}
          ${r.status === 'cancelled' ? html`<span class="subtle">Dibatalkan ${r.cancelled_by_name}: ${r.cancel_reason}</span>` : null}
          ${r.status === 'done' ? html`<span class="subtle">Ditangani ${r.done_by_name}${r.done_note ? ': ' + r.done_note : ''}</span>` : null}
        </div>
        ${r.can.correct || r.can.cancel ? html`<${MoreMenu} iconOnly items=${[
          { label: 'Koreksi barang atau jumlah', icon: 'edit', hidden: !r.can.correct, onClick: () => open('correct', r) },
          { label: 'Ubah harga', icon: 'wallet', hidden: !r.can.cost || r.waste.value === null, onClick: () => open('cost', r) },
          { label: 'Batalkan laporan', icon: 'x', danger: true, hidden: !r.can.cancel, onClick: () => open('cancel', r) }]} />` : null}
      </div>
      ${r.can.cost && r.waste.needs_cost ? html`<${Button} kind="primary" icon="wallet" onClick=${() => open('cost', r)}>Isi harga<//>` : null}
      ${r.can.done ? html`<${Button} icon="check" onClick=${() => open('done', r)}>Sudah ditangani<//>` : r.status === 'open' ? html`<${ReportBadge} status="open" />` : r.status === 'cancelled' ? html`<${ReportBadge} status="cancelled" />` : null}
    </div>`)}</div>
    ${act?.t === 'done' ? html`<${ConfirmSheet} title=${act.r.item_name + ' sudah ditangani?'} reason reasonLabel="Catatan untuk karyawan (boleh kosong)" confirmLabel="Ya, sudah" onClose=${close}
      onConfirm=${async (note) => { await api(`reports/${act.r.id}/done`, { method: 'POST', body: { note: note || null } }); toast('Laporan ditandai selesai.', 'success'); reload(); }} />` : null}
    ${act?.t === 'cancel' ? html`<${ConfirmSheet} title="Batalkan laporan ini?" message=${act.r.kind === 'damaged' ? 'Nilai Food Waste-nya ikut dibatalkan di Cashflow. Laporannya tetap tersimpan di riwayat.' : 'Laporannya tetap tersimpan di riwayat.'} kind="danger" reason reasonRequired reasonLabel="Alasan" confirmLabel="Batalkan laporan" onClose=${close}
      onConfirm=${async (reason) => { await api(`reports/${act.r.id}/cancel`, { method: 'POST', body: { reason } }); toast('Laporan dibatalkan.', 'success'); reload(); }} />` : null}
    ${act?.t === 'correct' ? html`<${CorrectSheet} r=${act.r} onClose=${close} onDone=${reload} />` : null}
    ${act?.t === 'cost' ? html`<${CostSheet} r=${act.r} onClose=${close} onDone=${reload} />` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}`;
}

/** One report, opened from Cashflow ("sumber: laporan barang rusak"). */
export function ReportPage({ params }) {
  const { data, error, reload } = useApi('reports/' + params.id);
  return html`<div class="stack">
    <${PageHead} back="#/lapor" title="Laporan stok" subtitle=${data ? `${data.number} · ${dateOnly(data.business_date)}` : null} />
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : html`<${ReportRows} items=${[data]} reload=${reload} />`}
  </div>`;
}

export function ReportsPage({ query }) {
  const [status, setStatus] = useState(query.status || '');
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState(false);
  const { data, error, reload } = useApi('reports', { status, page });
  const review = can('stock.review');
  return html`<div class="stack">
    <${PageHead} title="Lapor Stok" subtitle="Barang habis, hampir habis, atau rusak" />
    ${allOutlets() ? null : html`<${Button} kind="primary" size="xl" block icon="camera" onClick=${() => setOpen(true)}>Buat laporan<//>`}
    <div class="between"><div class="section-title" style="margin:0">${review ? 'Laporan' : 'Laporan saya'}</div>
      <${Select} aria-label="Status laporan" style="width:auto" value=${status} onChange=${(v) => { setStatus(v); setPage(1); }} placeholder="Semua" options=${[{ value: 'open', label: 'Belum ditangani' }, ...(review ? [{ value: 'need_cost', label: 'Rusak, belum ada harga' }] : []), { value: 'done', label: 'Sudah ditangani' }, { value: 'cancelled', label: 'Dibatalkan' }]} /></div>
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="camera" title="Belum ada laporan" />` : html`
      <${ReportRows} items=${data.items} reload=${reload} />
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
    ${open ? html`<${ReportSheet} onClose=${() => setOpen(false)} onDone=${reload} />` : null}
  </div>`;
}
