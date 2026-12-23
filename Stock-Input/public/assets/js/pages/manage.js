// Owner/Admin: what waits for approval, which raw materials are counted, rules, activity.
import { html, useState, useApi, api, toast, dateTime, dateOnly, timeOnly } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Field, Textarea, Badge, PageHead, Photo, Sheet, ConfirmSheet, Pager, Switch, Select, SearchBox, Qty, Alert, outletLabel } from '../ui.js';
import { PhotoPick } from '../kit.js';
import { DAYS, DAYS_SHORT, longDate, photoForm, useRange } from '../stk.js';
import { ReportRows } from './reports.js';

export function ReviewQueue() {
  const d = useApi('deliveries', { status: 'submitted' });
  const c = useApi('counts', { status: 'submitted' });
  const r = useApi('reports', { status: 'open' });
  const w = useApi('reports', { status: 'need_cost' });
  const err = d.error || c.error || r.error || w.error;
  const again = () => { r.reload(); w.reload(); };
  if (err && !(d.data && c.data && r.data && w.data)) return html`<${ErrorBox} error=${err} onRetry=${() => { d.reload(); c.reload(); again(); }} />`;
  if (!d.data || !c.data || !r.data || !w.data) return html`<${Loading} rows=${5} />`;
  const priced = r.data.items.filter((x) => !w.data.items.some((y) => y.id === x.id)); // each report once
  const none = !d.data.items.length && !c.data.items.length && !priced.length && !w.data.items.length;
  return html`<div class="stack">
    <${PageHead} title="Periksa" subtitle="Yang menunggu persetujuan Anda" />
    ${none ? html`<${Empty} icon="checkCircle" title="Semua sudah diperiksa" />` : null}
    ${d.data.items.length ? html`<section class="card"><div class="card-head"><h2>Barang datang</h2></div><ul class="list">${d.data.items.map((x) => html`<li key=${x.id}><a class="list-item" href=${'#/barang/' + x.id}>
      <div class="grow"><div class="title">${x.supplier || x.source_no}${outletLabel(x.outlet_name) ? ' · ' + x.outlet_name : ''}</div><div class="meta">${x.submitted_by_name} · ${dateOnly(x.date)} ${timeOnly(x.submitted_at)} · ${x.lines} barang</div>
        ${x.problems ? html`<${Badge} kind="warning" plain>${x.problems} bermasalah<//>` : html`<${Badge} kind="success" plain>Semua sesuai<//>`}</div><${Icon} name="chevR" class="chev" /></a></li>`)}</ul></section>` : null}
    ${c.data.items.length ? html`<section class="card"><div class="card-head"><h2>Hitung stok</h2></div><ul class="list">${c.data.items.map((x) => html`<li key=${x.id}><a class="list-item" href=${'#/periksa/hitung/' + x.id}>
      <div class="grow"><div class="title">${longDate(x.business_date)}${outletLabel(x.outlet_name) ? ' · ' + x.outlet_name : ''}</div><div class="meta">${x.submitted_by_name} · ${timeOnly(x.submitted_at)} · ${x.lines} bahan</div>
        ${x.with_difference ? html`<${Badge} kind="warning" plain>${x.with_difference} berbeda<//>` : html`<${Badge} kind="success" plain>Sama dengan sistem<//>`}</div><${Icon} name="chevR" class="chev" /></a></li>`)}</ul></section>` : null}
    ${w.data.items.length ? html`<section class="stack-sm"><div class="section-title">Barang rusak, isi harganya</div><${ReportRows} items=${w.data.items} reload=${again} /></section>` : null}
    ${priced.length ? html`<section class="stack-sm"><div class="section-title">Laporan stok</div><${ReportRows} items=${priced} reload=${again} /></section>` : null}
    <a class="link-btn" href="#/hitung/riwayat">Lihat riwayat hitung stok</a>
  </div>`;
}

// ------------------------------------------------------------------ which raw materials are counted

const dayText = (w) => (w === '1234567' ? 'Setiap hari' : w.split('').map((x) => DAYS_SHORT[x]).join(', '));

function DayPicker({ value, onChange }) {
  const on = new Set(String(value || '').split(''));
  return html`<div class="days">${[1, 2, 3, 4, 5, 6, 7].map((d) => html`<button type="button" aria-pressed=${on.has(String(d))} aria-label=${DAYS[d]} class=${on.has(String(d)) ? 'on' : ''}
    onClick=${() => { const n = new Set(on); if (n.has(String(d))) n.delete(String(d)); else n.add(String(d)); onChange([...n].sort().join('')); }}>${DAYS_SHORT[d]}</button>`)}</div>`;
}

function AddItemsSheet({ onClose, onDone }) {
  const { data, error, reload } = useApi('check-items/available');
  const [q, setQ] = useState('');
  const [sel, setSel] = useState([]);
  const [f, setF] = useState({ weekdays: '1234567', photo_required: false });
  const [busy, setBusy] = useState(false);
  const free = (data?.items || []).filter((i) => !i.configured);
  const list = free.filter((i) => !q || i.name.toLowerCase().includes(q.toLowerCase()));
  const all = list.length > 0 && list.every((i) => sel.includes(i.id));
  const save = async () => {
    setBusy(true);
    try { await api('check-items', { method: 'POST', body: { inventory_item_ids: sel, ...f } }); toast(sel.length + ' bahan ditambahkan.', 'success'); onDone(); onClose(); } catch (e) { toast(e.fields ? Object.values(e.fields)[0] : e.message, 'error'); setBusy(false); }
  };
  return html`<${Sheet} title="Pilih bahan yang dihitung" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!sel.length || !f.weekdays} onClick=${save}>Tambah${sel.length ? ` ${sel.length} bahan` : ''}<//>`}>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : !free.length ? html`<${Empty} icon="box" title="Semua bahan sudah ada di daftar" />` : html`<div class="stack">
      <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari bahan" />
      <label class="check"><input type="checkbox" checked=${all} onChange=${() => setSel(all ? sel.filter((id) => !list.some((i) => i.id === id)) : [...new Set([...sel, ...list.map((i) => i.id)])])} />Pilih semua (${list.length})</label>
      <ul class="list card">${list.map((i) => html`<li key=${i.id}><label class="list-item" style="cursor:pointer"><input type="checkbox" class="tick" checked=${sel.includes(i.id)} onChange=${() => setSel(sel.includes(i.id) ? sel.filter((x) => x !== i.id) : [...sel, i.id])} />
        <span class="grow"><span class="title" style="display:block">${i.name}</span><span class="meta">${[i.category, i.unit].filter(Boolean).join(' · ')}</span></span></label></li>`)}</ul>
      ${sel.length ? html`<${Field} label="Dihitung hari apa?"><${DayPicker} value=${f.weekdays} onChange=${(v) => setF({ ...f, weekdays: v })} /><//>
        <${Switch} label="Wajib foto" checked=${f.photo_required} onChange=${(v) => setF({ ...f, photo_required: v })} />` : null}
    </div>`}
  <//>`;
}

function ItemSheet({ item, onClose, onDone }) {
  const [f, setF] = useState({ weekdays: item.weekdays, photo_required: item.photo_required, instructions: item.instructions || '', is_active: item.is_active });
  const [example, setExample] = useState(item.example_photo);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [del, setDel] = useState(false);
  const save = async () => {
    setBusy(true);
    setErr(null);
    try { await api('check-items/' + item.id, { method: 'PUT', body: { ...f, instructions: f.instructions.trim() || null } }); toast('Tersimpan.', 'success'); onDone(); onClose(); } catch (e) { setErr(e); setBusy(false); }
  };
  const find = (r) => r.items?.find((i) => i.id === item.id)?.example_photo ?? null;
  return html`<${Sheet} title=${item.name} onClose=${busy ? null : onClose} footer=${html`<${Button} kind="ghost" class="btn-icon" icon="trash" aria-label="Hapus dari daftar" disabled=${busy} onClick=${() => setDel(true)} /><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Dihitung hari apa?" error=${err?.fields?.weekdays}><${DayPicker} value=${f.weekdays} onChange=${(v) => setF({ ...f, weekdays: v })} /><//>
      <${Switch} label="Wajib foto" hint="Karyawan memotret bahan saat menghitung" checked=${f.photo_required} onChange=${(v) => setF({ ...f, photo_required: v })} />
      <${Field} label="Petunjuk (boleh kosong)"><${Textarea} value=${f.instructions} onInput=${(v) => setF({ ...f, instructions: v })} rows="2" maxlength="500" placeholder="Misalnya: hitung juga yang di gudang belakang" /><//>
      <div class="field"><label>Contoh foto</label><${PhotoPick} camera label="Pilih foto" alt="Contoh foto" src=${example ? html`<${Photo} src=${example} class="" alt="Contoh foto" />` : null}
        upload=${async (file, net) => { setExample(find(await api(`check-items/${item.id}/example`, { method: 'POST', form: photoForm(file), ...net }))); toast('Contoh foto tersimpan.', 'success'); onDone(); }}
        remove=${async () => { await api(`check-items/${item.id}/example`, { method: 'DELETE' }); setExample(null); onDone(); }} /></div>
      <${Switch} label="Aktif" hint="Matikan untuk berhenti menghitung sementara" checked=${f.is_active} onChange=${(v) => setF({ ...f, is_active: v })} />
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
    ${del ? html`<${ConfirmSheet} title="Hapus dari daftar hitung?" message=${item.name + ' tidak diminta dihitung lagi. Bahannya tetap ada di Inventory.'} kind="danger" confirmLabel="Hapus" onClose=${() => setDel(false)}
      onConfirm=${async () => { await api('check-items/' + item.id, { method: 'DELETE' }); toast('Dihapus dari daftar.', 'success'); onDone(); setTimeout(onClose, 0); }} />` : null}
  <//>`;
}

export function CheckItems() {
  const { data, error, reload } = useApi('check-items');
  const [add, setAdd] = useState(false);
  const [edit, setEdit] = useState(null);
  return html`<div class="stack">
    <${PageHead} title="Daftar Hitung" subtitle="Bahan yang dihitung karyawan" actions=${html`<${Button} kind="primary" icon="plus" onClick=${() => setAdd(true)}>Tambah<//>`} />
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="box" title="Belum ada bahan">Pilih bahan dari Inventory yang harus dihitung setiap hari atau hari tertentu.<//>` : html`
      <ul class="list card">${data.items.map((i) => html`<li key=${i.id}><button class="list-item" onClick=${() => setEdit(i)}>
        ${i.example_photo ? html`<${Photo} src=${i.example_photo} class="thumb sm" alt="" />` : null}
        <div class="grow"><div class="title">${i.name}${i.is_active ? null : html` <${Badge}>Nonaktif<//>`}${i.item_active ? null : html` <${Badge} kind="danger">Nonaktif di Inventory<//>`}</div>
          <div class="meta">${dayText(i.weekdays)}${i.photo_required ? ' · wajib foto' : ''} · stok sistem <${Qty} value=${i.on_hand} unit=${i.unit} /></div></div>
        <${Icon} name="chevR" class="chev" /></button></li>`)}</ul>`}
    ${add ? html`<${AddItemsSheet} onClose=${() => setAdd(false)} onDone=${reload} />` : null}
    ${edit ? html`<${ItemSheet} item=${edit} onClose=${() => setEdit(null)} onDone=${reload} />` : null}
  </div>`;
}

// ------------------------------------------------------------------ rules & activity

export function SettingsPage() {
  const { data, error, reload } = useApi('settings');
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!data) return html`<${Loading} />`;
  // Every switch saves itself: nothing to forget.
  const save = async (key, value) => { try { await api('settings', { method: 'PUT', body: { [key]: value } }); toast('Aturan tersimpan.', 'success'); await reload(); } catch (e) { toast(e.fields ? Object.values(e.fields)[0] : e.message, 'error'); await reload(); } };
  return html`<div class="stack">
    <${PageHead} title="Pengaturan" />
    <div class="card card-pad stack">${data.fields.filter((f) => f.type === 'bool').map((f) => html`<${Switch} key=${f.key} label=${f.label} hint=${f.hint} checked=${f.value} onChange=${(v) => save(f.key, v)} />`)}</div>
  </div>`;
}

export function ActivityPage() {
  const [group, setGroup] = useState('');
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('7', () => setPage(1));
  const { data, error, reload } = useApi('activity', { group, ...range, page });
  return html`<div class="stack">
    <${PageHead} title="Riwayat" subtitle="Siapa melakukan apa, dan kapan" />
    <div class="filters">${rangeSelect}<${Select} aria-label="Jenis aktivitas" value=${group} onChange=${(v) => { setGroup(v); setPage(1); }} placeholder="Semua jenis" options=${Object.entries(data?.groups || {}).map(([value, label]) => ({ value, label }))} /></div>
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="file" title="Tidak ada aktivitas" />` : html`
      <ul class="list card">${data.items.map((a) => html`<li class="list-item static top" key=${a.id}><div class="grow"><div class="title">${a.label}${a.target_label ? html` <span class="subtle">· ${a.target_label}</span>` : null}</div>
        <div class="meta">${a.actor_name} · ${dateTime(a.created_at)}</div>${a.context?.note ? html`<div class="meta">${a.context.note}</div>` : null}</div></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}
