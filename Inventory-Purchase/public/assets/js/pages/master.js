import { html, useState, useEffect, useRef, useApi, api, can, qty, toast, toastError, errorFields, normalizeDecimal, dateOnly, navigate } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, Badge, SearchBox, Empty, Sheet, Field, Input, DecimalInput, MoneyInput, Select, Textarea, Alert, Switch, ConfirmSheet, SubNav, Qty } from '../ui.js';
import { useDraft, DraftNote, Fold } from '../kit.js';

const DIMENSIONS = { mass: 'Berat', volume: 'Volume', count: 'Jumlah (pcs)' };

/** Data Master = one menu item; its parts are tabs (a dropdown on phones). */
function MasterTabs({ on }) {
  return html`<${SubNav} items=${[
    { href: '#/master/bahan', label: 'Bahan Baku', on: on === 'bahan' },
    { href: '#/master/kategori', label: 'Kategori', on: on === 'kategori' },
    { href: '#/master/satuan', label: 'Satuan', on: on === 'satuan' },
    { href: '#/master/supplier', label: 'Supplier', on: on === 'supplier' },
  ]} />`;
}

// ================================================================ raw materials

export function Items({ query = {} }) {
  const [search, setSearch] = useState('');
  const [cat, setCat] = useState(query.kategori || '');
  const [inactive, setInactive] = useState(false);
  const [edit, setEdit] = useState(null);
  const { data, error, loading, reload } = useApi('items', { search, include_inactive: inactive ? 1 : undefined });
  const units = useApi('units');
  const cats = useApi('categories');
  const all = data || [];
  const list = all.filter((i) => (cat === '' ? true : cat === 'none' ? !i.category_id : String(i.category_id) === cat));
  const without = all.filter((i) => !i.category_id && i.status === 'active').length;
  const catOptions = [...(cats.data || []).map((c) => ({ value: c.id, label: c.name })), { value: 'none', label: `Tanpa kategori (${without})` }];

  return html`<div>
    <${PageHead} title="Data Master" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => { setEdit({}); }}>Bahan<//>`} />
    <${MasterTabs} on="bahan" />
    <div class="toolbar">
      <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari nama atau kode…" />
      <${Select} value=${cat} onChange=${setCat} placeholder="Semua kategori" options=${catOptions} aria-label="Kategori" />
      <label class="check" style="min-height:32px"><input type="checkbox" checked=${inactive} onChange=${(e) => setInactive(e.currentTarget.checked)} />Tampilkan yang nonaktif</label>
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : all.length === 0 ? html`<${Empty} icon="layers" title=${search ? 'Bahan tidak ditemukan' : 'Belum ada bahan baku'}>${search ? 'Coba kata lain.' : 'Tambahkan bahan pertama, mis. Roti tawar (pcs), Cokelat (gram).'}<//>` : list.length === 0 ? html`<${Empty} icon="tag" title="Tidak ada bahan di kategori ini"><a href="#/master/kategori">Atur isi kategori</a><//>` : html`
    ${cats.data && !cats.data.length ? html`<div style="margin-bottom:10px"><${Alert} kind="info">Belum ada kategori. <a href="#/master/kategori"><b>Buat kategori</b></a> agar daftar bahan lebih rapi.<//></div>` : null}
    <ul class="list card">${list.map((i) => html`<li><button class="list-item" onClick=${() => setEdit(i)}>
      <div class="grow">
        <div class="row" style="gap:8px"><span class="title">${i.name}</span>${i.status !== 'active' ? html`<${Badge} plain>Nonaktif<//>` : null}</div>
        <div class="meta">${i.category_name || 'Tanpa kategori'}${i.sku ? ' · ' + i.sku : ''} · min <${Qty} value=${i.min_stock} unit=${i.unit_code} /></div>
        <div class="meta">Stok <b class="amount"><${Qty} value=${i.on_hand} unit=${i.unit_code} /></b></div>
      </div>
      <${Icon} name="chevR" class="chev" />
    </button></li>`)}</ul>`}
    ${edit ? html`<${ItemSheet} item=${edit} units=${units.data || []} categories=${cats.data || []} onNewCategory=${cats.reload} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); cats.reload(); return reload(); }} />` : null}
  </div>`;
}

/** "+ Kategori baru" directly inside the item form: type a name, it is created and chosen. */
function CategoryPick({ value, onChange, categories, error, onCreated }) {
  const [adding, setAdding] = useState(false);
  const [name, setName] = useState('');
  const [err, setErr] = useState(null);
  const create = async () => {
    setErr(null);
    try {
      const r = await api('categories', { method: 'POST', body: { name } });
      await onCreated();
      onChange(String(r.id));
      setAdding(false);
      setName('');
      toast('Kategori ditambahkan.', 'success');
    } catch (e) { setErr(errorFields(e).name || e.message); }
  };
  if (adding) {
    return html`<${Field} label="Nama kategori baru" error=${err}>
      <div class="stack-sm"><${Input} value=${name} onInput=${setName} maxlength="80" placeholder="Mis. Bahan kering" autofocus aria-label="Nama kategori baru" />
      <div class="row"><${Button} size="sm" onClick=${() => { setAdding(false); }}>Batal<//><${Button} size="sm" kind="primary" icon="check" disabled=${!name.trim()} onClick=${create}>Buat kategori<//></div></div>
    <//>`;
  }
  return html`<${Field} label="Kategori" error=${error}>
    <${Select} value=${value} onChange=${(v) => (v === '+' ? setAdding(true) : onChange(v))} placeholder="Tanpa kategori" aria-label="Kategori"
      options=${[...categories.filter((c) => c.status === 'active' || String(c.id) === value).map((c) => ({ value: c.id, label: c.name })), { value: '+', label: '+ Kategori baru…' }]} />
  <//>`;
}

function ItemSheet({ item, units, categories, onNewCategory, onClose, onSaved }) {
  const isNew = !item.id;
  const [f, setF, draft] = useDraft(isNew ? 'bahan-baru' : 'bahan-' + item.id, {
    name: item.name || '', sku: item.sku || '', category_id: item.category_id ? String(item.category_id) : '',
    base_unit_id: item.base_unit_id ? String(item.base_unit_id) : '', min_stock: item.min_stock || '', notes: item.notes || '',
    status: item.status || 'active', opening_stock: '',
  });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [pack, setPack] = useState({ name: '', factor: '' });
  const [packs, setPacks] = useState((item.purchase_units || []).filter((u) => u.ref.startsWith('i:')));
  const fields = errorFields(err);
  const set = (p) => setF((x) => ({ ...x, ...p }));
  const unit = units.find((u) => String(u.id) === f.base_unit_id);

  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const body = { ...f, category_id: f.category_id || null, min_stock: normalizeDecimal(f.min_stock) || '0', opening_stock: isNew ? normalizeDecimal(f.opening_stock) || undefined : undefined };
      await api(isNew ? 'items' : 'items/' + item.id, { method: isNew ? 'POST' : 'PUT', body });
      draft.clear();
      toast(isNew ? 'Bahan baku ditambahkan.' : 'Perubahan disimpan.', 'success');
      onSaved();
    } catch (e) { setErr(e); setBusy(false); }
  };
  const addPack = async () => {
    try {
      const r = await api(`items/${item.id}/units`, { method: 'POST', body: { name: pack.name, factor: normalizeDecimal(pack.factor) || pack.factor } });
      setPacks([...packs, { ref: 'i:' + r.id, label: pack.name, factor: normalizeDecimal(pack.factor) }]);
      setPack({ name: '', factor: '' });
      toast('Kemasan ditambahkan.', 'success');
    } catch (e) { toastError(e); }
  };
  const disablePack = async (p) => {
    try {
      await api(`items/${item.id}/units/${p.ref.slice(2)}`, { method: 'PUT', body: { name: p.label, factor: p.factor, status: 'inactive' } });
      setPacks(packs.filter((x) => x.ref !== p.ref));
    } catch (e) { toastError(e); }
  };
  const [off, setOff] = useState(false);
  const toggleArchive = async () => {
    try {
      await api(`items/${item.id}/${item.status === 'active' ? 'archive' : 'restore'}`, { method: 'POST' });
      toast(item.status === 'active' ? 'Bahan dinonaktifkan.' : 'Bahan diaktifkan kembali.', 'success');
      onSaved();
    } catch (e) { toastError(e); }
  };

  const activeUnits = units.filter((u) => u.status === 'active' || String(u.id) === f.base_unit_id);

  return html`<${Sheet} title=${isNew ? 'Bahan baku baru' : 'Ubah ' + item.name} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Field} label="Nama bahan" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="120" placeholder="Mis. Roti tawar" invalid=${!!fields.name} /><//>
      <div class="grid-2 collapse">
        <${Field} label="Satuan dasar" error=${fields.base_unit_id} hint="Stok & resep POS dihitung dalam satuan ini.">
          <${Select} value=${f.base_unit_id} onChange=${(v) => set({ base_unit_id: v })} placeholder="Pilih…" invalid=${!!fields.base_unit_id}
            options=${activeUnits.map((u) => ({ value: u.id, label: `${u.name} (${u.code})` }))} />
        <//>
        <${CategoryPick} value=${f.category_id} onChange=${(v) => set({ category_id: v })} categories=${categories} error=${fields.category_id} onCreated=${onNewCategory} />
      </div>
      <div class="grid-2 collapse">
        <${Field} label="Batas minimum stok" error=${fields.min_stock} hint="Di bawah angka ini stok ditandai Menipis.">
          <div class="input-group"><${DecimalInput} value=${f.min_stock} onInput=${(v) => set({ min_stock: v })} placeholder="0" /><span class="addon">${unit?.code || '—'}</span></div>
        <//>
        ${isNew && can('stock.adjust') ? html`<${Field} label="Stok awal (opsional)" error=${fields.opening_stock} hint="Dicatat sebagai pergerakan 'Stok awal' di riwayat.">
        <div class="input-group"><${DecimalInput} value=${f.opening_stock} onInput=${(v) => set({ opening_stock: v })} placeholder="0" /><span class="addon">${unit?.code || '—'}</span></div>
        <//>` : null}
      </div>
      <${Fold} title="Kode dan catatan" hint="Tidak wajib diisi" open=${!!(f.sku || f.notes || fields.sku)}><div class="stack">
        <${Field} label="Kode/SKU" error=${fields.sku}><${Input} value=${f.sku} onInput=${(v) => set({ sku: v })} maxlength="40" /><//>
        <${Field} label="Catatan"><${Textarea} value=${f.notes} onInput=${(v) => set({ notes: v })} maxlength="500" /><//>
      </div><//>
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />

      ${!isNew ? html`<${Fold} title="Kemasan beli" hint=${packs.length ? packs.length + ' kemasan' : 'Mis. 1 pack = 20 pcs'}><div class="stack-sm">
        <p class="subtle">Mis. "Pack isi 20" = 20 pcs. Satuan sejenis (kg ↔ gram, liter ↔ ml) sudah otomatis tersedia.</p>
        ${packs.map((p) => html`<div class="between line-card"><span>${p.label} = <b class="num">${qty(p.factor)} ${item.unit_code}</b></span><${Button} size="sm" kind="ghost" icon="trash" aria-label=${'Nonaktifkan ' + p.label} onClick=${() => disablePack(p)} /></div>`)}
        <div class="grid-2 collapse">
          <${Input} value=${pack.name} onInput=${(v) => setPack({ ...pack, name: v })} placeholder="Nama kemasan, mis. Pack isi 20" maxlength="40" />
          <div class="input-group"><${DecimalInput} value=${pack.factor} onInput=${(v) => setPack({ ...pack, factor: v })} placeholder="Isi" /><span class="addon">${item.unit_code}</span></div>
        </div>
        <${Button} size="sm" icon="plus" onClick=${addPack} disabled=${!pack.name.trim() || !normalizeDecimal(pack.factor)}>Tambah kemasan<//>
      </div><//>
      <${Button} kind=${item.status === 'active' ? 'danger' : ''} onClick=${item.status === 'active' ? () => { setOff(true); } : toggleArchive}>${item.status === 'active' ? 'Nonaktifkan bahan' : 'Aktifkan kembali'}<//>` : null}
      ${off ? html`<${ConfirmSheet} title=${'Nonaktifkan ' + item.name + '?'} kind="danger" confirmLabel="Nonaktifkan" message="Bahan tidak muncul lagi saat belanja dan hitung stok. Riwayatnya tetap tersimpan dan bisa diaktifkan lagi." onClose=${() => setOff(false)} onConfirm=${toggleArchive} />` : null}
    </div>
  <//>`;
}

// ================================================================ suppliers

export function Suppliers() {
  const [inactive, setInactive] = useState(false);
  const [edit, setEdit] = useState(null);
  const [search, setSearch] = useState('');
  const { data, error, loading, reload } = useApi('suppliers', { include_inactive: inactive ? 1 : undefined });
  const list = (data || []).filter((s) => !search || s.name.toLowerCase().includes(search.toLowerCase()));

  return html`<div>
    <${PageHead} title="Data Master" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => setEdit({})}>Supplier<//>`} />
    <${MasterTabs} on="supplier" />
    <div class="toolbar">
      <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari supplier…" />
      <label class="check" style="min-height:32px"><input type="checkbox" checked=${inactive} onChange=${(e) => setInactive(e.currentTarget.checked)} />Tampilkan yang nonaktif</label>
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : list.length === 0 ? html`<${Empty} icon="store" title=${search ? 'Supplier tidak ditemukan' : 'Belum ada supplier'} />` : html`
    <p class="subtle" style="margin-bottom:8px">Buka satu supplier untuk mengatur bahan apa saja yang bisa dipesan darinya dan harga standarnya.</p>
    <ul class="list card">${list.map((s) => html`<li><a class="list-item" href=${'#/master/supplier/' + s.id}>
      <div class="grow">
        <div class="row" style="gap:8px"><span class="title">${s.name}</span>${s.status !== 'active' ? html`<${Badge} plain>Nonaktif<//>` : null}</div>
        <div class="meta">${[s.phone, s.item_count ? s.item_count + ' bahan' : 'Belum ada bahan', s.purchase_count ? s.purchase_count + ' pembelian' : null, s.last_purchase ? 'terakhir ' + dateOnly(s.last_purchase) : null].filter(Boolean).join(' · ')}</div>
      </div>
      <${Icon} name="chevR" class="chev" />
    </a></li>`)}</ul>`}
    ${edit ? html`<${SupplierSheet} supplier=${edit} onClose=${() => setEdit(null)} onSaved=${(id) => { setEdit(null); if (id) navigate('/master/supplier/' + id); else reload(); }} />` : null}
  </div>`;
}

/**
 * One supplier (pabrik): which raw materials can be ordered there, per which unit, at which standard price.
 * A Request Order for this supplier shows only these items and fills in the price by itself.
 */
export function SupplierPage({ params }) {
  const list = useApi('suppliers', { include_inactive: 1 });
  const linked = useApi(`suppliers/${params.id}/items`);
  const items = useApi('items');
  const [rows, setRows] = useState(null);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [pick, setPick] = useState(false);
  const [edit, setEdit] = useState(false);
  const [q, setQ] = useState('');
  const price = (v) => (v === null || v === undefined ? '' : String(v).replace(/\.0+$/, ''));
  const start = (d) => d.items.map((i) => ({ item_id: i.item_id, unit_ref: i.unit_ref, unit_label: i.unit_label, name: i.item_name, price: price(i.price) }));
  useEffect(() => { if (linked.data) setRows(start(linked.data)); }, [linked.data]);
  const byId = Object.fromEntries((items.data || []).map((i) => [i.id, i]));
  const failed = list.error || linked.error || items.error;
  if (failed) return html`<${PageHead} title="Supplier" back="#/master/supplier" /><${ErrorBox} error=${failed} onRetry=${() => { list.reload(); linked.reload(); items.reload(); }} />`;
  const s = (list.data || []).find((x) => String(x.id) === String(params.id));
  if (!list.data || !items.data || !rows) return html`<${Loading} rows="5" />`;
  if (!s) return html`<${PageHead} title="Supplier" back="#/master/supplier" /><${Empty} icon="store" title="Supplier tidak ditemukan" />`;
  const plain = (x) => JSON.stringify(x.map(({ item_id, unit_ref, price: p }) => [item_id, unit_ref, String(p)]).sort((a, b) => a[0] - b[0]));
  const changed = plain(rows) !== plain(start(linked.data));
  const set = (id, patch) => { setErr(null); setRows(rows.map((r) => (r.item_id === id ? { ...r, ...patch } : r))); };
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(`suppliers/${s.id}/items`, { method: 'PUT', body: { items: rows.map((r) => ({ item_id: r.item_id, unit_ref: r.unit_ref, price: r.price === '' ? null : r.price })) } });
      toast('Daftar bahan ' + s.name + ' disimpan.', 'success');
      await Promise.all([linked.reload(), list.reload()]);
    } catch (e) { setErr(e); }
    setBusy(false);
  };
  const term = q.trim().toLowerCase();
  const noPrice = rows.filter((r) => r.price === '' || Number(r.price) === 0).length;

  return html`<div class="stack-lg">
    <${PageHead} title=${s.name} subtitle=${[s.phone, s.address].filter(Boolean).join(' · ') || 'Supplier'} back="#/master/supplier" actions=${html`<${Button} size="sm" icon="edit" onClick=${() => setEdit(true)}>Ubah data<//>`} />
    ${s.status !== 'active' ? html`<${Alert} kind="warning">Supplier ini nonaktif, jadi tidak bisa dipilih di Request Order.<//>` : null}
    ${err && !Object.keys(fields).length ? html`<${ErrorBox} error=${err} />` : null}
    <section class="stack">
      <div class="between"><div><h2>Bahan yang dijual di sini</h2><p class="subtle">Request Order untuk supplier ini hanya menampilkan bahan di bawah, dan harganya terisi sendiri.</p></div></div>
      ${rows.length > 8 ? html`<${SearchBox} value=${q} onInput=${setQ} placeholder="Cari bahan…" />` : null}
      ${rows.length === 0 ? html`<div class="card"><${Empty} icon="box" title="Belum ada bahan">Pilih bahan yang bisa dipesan dari ${s.name}.<br /><br /><${Button} kind="primary" icon="plus" onClick=${() => setPick(true)}>Pilih bahan<//><//></div>` : html`
      <section class="card"><ul class="list">${rows.filter((r) => !term || r.name.toLowerCase().includes(term)).map((r) => {
        const i = rows.indexOf(r);
        const item = byId[r.item_id];
        const units = unitsOf(item);
        const options = units.some((u) => u.ref === r.unit_ref) ? units : [{ ref: r.unit_ref, label: r.unit_label }, ...units];
        const bad = fields[`items.${i}.price`] || fields[`items.${i}.unit_ref`] || fields[`items.${i}.item_id`];
        return html`<li class="sup-item" key=${r.item_id}>
          <span class="nm">${r.name}${item ? null : html` <${Badge} plain>Nonaktif<//>`}</span>
          <div class="pr"><${MoneyInput} value=${r.price} onInput=${(v) => set(r.item_id, { price: v })} placeholder="Belum diisi" aria-label=${'Harga standar ' + r.name} /><span class="subtle">per</span>
            <${Select} value=${r.unit_ref} onChange=${(v) => set(r.item_id, { unit_ref: v })} options=${options.map((u) => ({ value: u.ref, label: u.label }))} aria-label=${'Satuan harga ' + r.name} /></div>
          <${Button} kind="ghost" size="sm" class="btn-icon" icon="trash" aria-label=${'Lepas ' + r.name} onClick=${() => { setErr(null); setRows(rows.filter((x) => x !== r)); }} />
          ${bad ? html`<div class="error">${bad}</div>` : null}
        </li>`;
      })}</ul></section>
      <${Button} block icon="plus" onClick=${() => setPick(true)}>Tambah atau lepas bahan<//>
      ${noPrice ? html`<p class="subtle">${noPrice} bahan belum punya harga standar. Pembuat Request Order harus mengisi harganya sendiri.</p>` : null}`}
    </section>
    ${changed ? html`<div class="sticky-foot"><div class="btn-row"><${Button} onClick=${() => { setErr(null); setRows(start(linked.data)); }}>Batal<//><${Button} kind="primary" icon="check" loading=${busy} onClick=${save}>Simpan daftar bahan<//></div></div>` : null}
    ${pick ? html`<${SupplierPick} items=${items.data} rows=${rows} onClose=${() => setPick(false)} onDone=${(ids) => {
      setErr(null);
      setRows(pickRows(rows, items.data, ids));
      setPick(false);
    }} />` : null}
    ${edit ? html`<${SupplierSheet} supplier=${s} onClose=${() => setEdit(false)} onSaved=${() => { setEdit(false); list.reload(); }} />` : null}
  </div>`;
}

/** Purchase units of a raw material. The items list sends them as purchase_units, the lookups as units. */
export const unitsOf = (item) => item?.purchase_units || item?.units || [];

/**
 * The supplier's rows after the picker: kept rows stay as they are (price and unit untouched), newly ticked
 * materials are added once each with their base unit, unticked ones go. Never two rows for one material.
 */
export function pickRows(rows, items, ids) {
  const want = new Set([...ids].map(Number));
  const kept = [];
  const seen = new Set();
  for (const r of rows) if (want.has(Number(r.item_id)) && !seen.has(Number(r.item_id))) { seen.add(Number(r.item_id)); kept.push(r); }
  const added = [];
  for (const i of items) {
    if (!want.has(Number(i.id)) || seen.has(Number(i.id))) continue;
    const units = unitsOf(i);
    const u = units.find((x) => x.is_base) || units[0];
    if (!u) throw new Error(`Bahan "${i.name}" belum punya satuan, jadi belum bisa dipakai. Atur satuannya dulu di Data Master → Bahan.`);
    seen.add(Number(i.id));
    added.push({ item_id: i.id, unit_ref: u.ref, unit_label: u.label, name: i.name, price: '' });
  }
  return [...kept, ...added];
}

/** Tick the raw materials this supplier sells. */
function SupplierPick({ items, rows, onClose, onDone }) {
  const [q, setQ] = useState('');
  const [sel, setSel] = useState(() => new Set(rows.map((r) => Number(r.item_id))));
  const [err, setErr] = useState(null);
  const done = useRef(false);
  const term = q.trim().toLowerCase();
  const toggle = (id, on) => { setErr(null); setSel((x) => { const n = new Set(x); if (on) n.add(Number(id)); else n.delete(Number(id)); return n; }); };
  // One tap is enough: a second tap while the sheet closes does nothing, and an error keeps the sheet open with the reason.
  const use = () => {
    if (done.current) return;
    try { done.current = true; onDone(sel); } catch (e) { done.current = false; setErr(e); }
  };
  const shown = items.filter((i) => !term || i.name.toLowerCase().includes(term));
  const changed = sel.size !== rows.length || rows.some((r) => !sel.has(Number(r.item_id)));
  return html`<${Sheet} title="Pilih bahan" onClose=${onClose} guard=${changed} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" onClick=${use}>Pakai ${sel.size} bahan<//>`}>
    <div class="stack">
      <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari bahan…" />
      ${err ? html`<${ErrorBox} error=${err} />` : null}
      ${shown.length === 0 ? html`<${Empty} icon="search" title="Bahan tidak ditemukan" />` : html`<div class="card">${shown.map((i) => html`<label class="list-item" style="cursor:pointer" key=${i.id}>
        <input type="checkbox" style="width:22px;height:22px;flex:none" checked=${sel.has(Number(i.id))} onChange=${(e) => toggle(i.id, e.currentTarget.checked)} />
        <span class="grow"><span class="title wrap-anywhere" style="display:block">${i.name}</span><span class="meta">Satuan ${i.unit_code || i.unit || '-'}</span></span></label>`)}</div>`}
    </div>
  <//>`;
}

function SupplierSheet({ supplier, onClose, onSaved }) {
  const isNew = !supplier.id;
  const [f, setF, draft] = useDraft(isNew ? 'supplier-baru' : 'supplier-' + supplier.id, { name: supplier.name || '', phone: supplier.phone || '', address: supplier.address || '', notes: supplier.notes || '', status: supplier.status || 'active' });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const set = (p) => setF((x) => ({ ...x, ...p }));
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const saved = await api(isNew ? 'suppliers' : 'suppliers/' + supplier.id, { method: isNew ? 'POST' : 'PUT', body: f });
      draft.clear();
      toast(isNew ? 'Supplier disimpan. Sekarang pilih bahannya.' : 'Supplier disimpan.', 'success');
      onSaved(isNew ? saved.id : null);
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Supplier baru' : 'Ubah supplier'} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Field} label="Nama supplier / toko" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="120" invalid=${!!fields.name} /><//>
      <${Field} label="Nomor telepon (opsional)" error=${fields.phone}><${Input} type="tel" inputmode="tel" value=${f.phone} onInput=${(v) => set({ phone: v })} maxlength="30" invalid=${!!fields.phone} /><//>
      <${Field} label="Alamat (opsional)"><${Textarea} value=${f.address} onInput=${(v) => set({ address: v })} maxlength="255" /><//>
      <${Field} label="Catatan (opsional)"><${Textarea} value=${f.notes} onInput=${(v) => set({ notes: v })} maxlength="500" /><//>
      ${supplier.purchase_count ? html`<a class="btn btn-sm" href=${'#/beli?supplier=' + supplier.id} onClick=${onClose}>Lihat ${supplier.purchase_count} riwayat pembelian</a>` : null}
      <${Switch} label="Aktif" hint="Supplier nonaktif tidak bisa dipilih Staff." checked=${f.status === 'active'} onChange=${(on) => set({ status: on ? 'active' : 'inactive' })} />
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
  <//>`;
}

// ================================================================ categories

/**
 * Categories of raw materials: add, rename, hide, delete, and choose which materials belong to each one
 * (many at once, with checkboxes).
 */
export function Categories() {
  const cats = useApi('categories');
  const items = useApi('items');
  const [edit, setEdit] = useState(null);
  const [fill, setFill] = useState(null);
  const [del, setDel] = useState(null);
  const without = (items.data || []).filter((i) => !i.category_id).length;
  const refresh = () => Promise.all([cats.reload(), items.reload()]);

  return html`<div>
    <${PageHead} title="Kategori Bahan" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => { setEdit({}); }}>Kategori<//>`} />
    <${MasterTabs} on="kategori" />
    ${cats.loading && !cats.data ? html`<${Loading} rows="3" />` : cats.error ? html`<${ErrorBox} error=${cats.error} onRetry=${cats.reload} />` : cats.data.length === 0 ? html`
      <div class="card"><${Empty} icon="tag" title="Belum ada kategori">Contoh: Bahan kering, Bahan basah, Kemasan, Minuman.<br /><br /><${Button} kind="primary" icon="plus" onClick=${() => { setEdit({}); }}>Buat kategori pertama<//><//></div>` : html`
      <ul class="list card">${cats.data.map((c) => html`<li class="list-item static" key=${c.id}>
        <div class="grow"><div class="title">${c.name}${c.status !== 'active' ? html` <${Badge} plain>Nonaktif<//>` : null}</div><div class="meta">${c.item_count ? c.item_count + ' bahan' : 'Belum ada bahan'}</div></div>
        <${Button} size="sm" onClick=${() => { setFill(c); }}>Isi bahan<//>
        <${Button} size="sm" kind="ghost" class="btn-icon" icon="edit" aria-label=${'Ubah ' + c.name} onClick=${() => { setEdit(c); }} />
      </li>`)}</ul>
      ${without ? html`<p class="subtle" style="margin-top:10px"><a href="#/master/bahan?kategori=none">${without} bahan belum punya kategori</a>. Tekan "Isi bahan" untuk memasukkannya.</p>` : null}`}
    ${edit ? html`<${CategorySheet} cat=${edit} onClose=${() => setEdit(null)} onDelete=${() => { setDel(edit); setEdit(null); }} onSaved=${(id) => { const fresh = !edit.id; const name = edit.name; setEdit(null); refresh(); if (fresh && id) setFill({ id, name: name || '', isNew: true }); }} />` : null}
    ${fill ? html`<${CategoryItems} cat=${fill} items=${items} onClose=${() => setFill(null)} onSaved=${() => { setFill(null); refresh(); }} />` : null}
    ${del ? html`<${ConfirmSheet} title=${'Hapus kategori ' + del.name + '?'} kind="danger" confirmLabel="Hapus" message=${del.item_count ? del.item_count + ' bahan di dalamnya tidak ikut terhapus, hanya menjadi "Tanpa kategori".' : undefined} onClose=${() => setDel(null)}
      onConfirm=${async () => { await api('categories/' + del.id, { method: 'DELETE', query: { release: 1 } }); refresh(); toast('Kategori dihapus.', 'success'); }} />` : null}
  </div>`;
}

function CategorySheet({ cat, onClose, onSaved, onDelete }) {
  const isNew = !cat.id;
  const [f, setF] = useState({ name: cat.name || '', status: cat.status || 'active' });
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const save = async () => {
    setErr(null);
    try {
      const r = await api(isNew ? 'categories' : 'categories/' + cat.id, { method: isNew ? 'POST' : 'PUT', body: f });
      toast(isNew ? 'Kategori ditambahkan. Sekarang pilih bahannya.' : 'Kategori disimpan.', 'success');
      cat.name = f.name;
      onSaved(r.id);
    } catch (e) { setErr(e); }
  };
  return html`<${Sheet} title=${isNew ? 'Kategori baru' : 'Ubah kategori'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" disabled=${!f.name.trim()} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama kategori" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => setF({ ...f, name: v })} maxlength="80" placeholder="Mis. Bahan kering" invalid=${!!fields.name} autofocus /><//>
      ${isNew ? null : html`<${Switch} label="Dipakai" hint="Jika mati, kategori tidak bisa dipilih lagi." checked=${f.status === 'active'} onChange=${(on) => setF({ ...f, status: on ? 'active' : 'inactive' })} />`}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${isNew ? null : html`<div><${Button} kind="ghost" size="sm" icon="trash" onClick=${onDelete}>Hapus kategori ini<//></div>`}
    </div>
  <//>`;
}

/** Tick the materials that belong to this category. */
function CategoryItems({ cat, items, onClose, onSaved }) {
  const [search, setSearch] = useState('');
  const [sel, setSel] = useState(null);
  const list = items.data || [];
  useEffect(() => { if (!sel && items.data) setSel(Object.fromEntries(items.data.filter((i) => i.category_id === cat.id).map((i) => [i.id, true]))); }, [items.data]);
  const save = async () => {
    const r = await api(`categories/${cat.id}/items`, { method: 'PUT', body: { item_ids: list.filter((i) => sel[i.id]).map((i) => i.id) } });
    toast(`${r.item_count} bahan masuk kategori ini.`, 'success');
    onSaved();
  };
  const term = search.trim().toLowerCase();
  const count = sel ? Object.values(sel).filter(Boolean).length : 0;
  return html`<${Sheet} title=${'Isi kategori ' + (cat.name || 'baru')} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>${cat.isNew ? 'Nanti saja' : 'Batal'}<//><${Button} kind="primary" disabled=${!sel} onClick=${save}>Simpan (${count} bahan)<//>`}>
    <div class="stack">
      <p class="subtle">Centang bahan yang masuk kategori ini.</p>
      <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari bahan…" />
      ${!sel ? html`<${Loading} rows="4" />` : html`<div class="card">${list.filter((i) => !term || i.name.toLowerCase().includes(term)).map((i) => html`<label class="list-item" style="cursor:pointer" key=${i.id}>
        <input type="checkbox" style="width:22px;height:22px;flex:none" checked=${!!sel[i.id]} onChange=${(e) => { const on = e.currentTarget.checked; setSel((s) => ({ ...s, [i.id]: on })); }} />
        <span class="grow"><span class="title" style="display:block">${i.name}</span>${i.category_id && i.category_id !== cat.id ? html`<span class="meta">Sekarang di ${i.category_name}</span>` : null}</span>
      </label>`)}</div>`}
    </div>
  <//>`;
}

// ================================================================ units

export function UnitsPage() {
  const units = useApi('units');
  const [editUnit, setEditUnit] = useState(null);
  return html`<div>
    <${PageHead} title="Data Master" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => { setEditUnit({}); }}>Satuan<//>`} />
    <${MasterTabs} on="satuan" />
    ${units.loading && !units.data ? html`<${Loading} rows="4" />` : units.error ? html`<${ErrorBox} error=${units.error} onRetry=${units.reload} />` : html`
      <ul class="list card">${units.data.map((u) => html`<li class="list-item static" key=${u.id}>
        <div class="grow"><div class="title">${u.name} <span class="subtle">(${u.code})</span></div>
          <div class="meta">${DIMENSIONS[u.dimension]} · 1 ${u.code} = ${qty(u.factor)} ${u.dimension === 'mass' ? 'g' : u.dimension === 'volume' ? 'ml' : 'pcs'}${u.is_system ? ' · bawaan' : ''}${u.status !== 'active' ? ' · nonaktif' : ''}</div></div>
        ${u.is_system ? html`<${Icon} name="lock" class="chev" title="Satuan bawaan, tidak bisa diubah" />` : html`<${Button} size="sm" kind="ghost" class="btn-icon" icon="edit" aria-label=${'Ubah ' + u.name} onClick=${() => { setEditUnit(u); }} />`}
      </li>`)}</ul>`}
    ${editUnit ? html`<${UnitSheet} unit=${editUnit} onClose=${() => setEditUnit(null)} onSaved=${() => { setEditUnit(null); units.reload(); }} />` : null}
  </div>`;
}

function UnitSheet({ unit, onClose, onSaved }) {
  const isNew = !unit.id;
  const [f, setF] = useState({ code: unit.code || '', name: unit.name || '', dimension: unit.dimension || 'mass', factor: unit.factor || '', status: unit.status || 'active' });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const baseCode = f.dimension === 'mass' ? 'gram' : f.dimension === 'volume' ? 'ml' : 'pcs';
  const save = async () => {
    setBusy(true);
    try { await api(isNew ? 'units' : 'units/' + unit.id, { method: isNew ? 'POST' : 'PUT', body: { ...f, factor: normalizeDecimal(f.factor) || f.factor } }); toast('Satuan disimpan.', 'success'); onSaved(); } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Satuan baru' : 'Ubah satuan'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      ${unit.in_use ? html`<${Alert} kind="warning">Satuan sudah dipakai: jenis dan nilai konversinya dikunci agar riwayat tetap benar.<//>` : null}
      <div class="grid-2 collapse">
        <${Field} label="Kode" error=${fields.code} hint="Singkat, tanpa spasi. Mis. ons"><${Input} value=${f.code} onInput=${(v) => setF({ ...f, code: v })} maxlength="16" invalid=${!!fields.code} /><//>
        <${Field} label="Nama" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => setF({ ...f, name: v })} maxlength="40" placeholder="Mis. ons" invalid=${!!fields.name} /><//>
      </div>
      <${Field} label="Jenis satuan" error=${fields.dimension}>
        <${Select} value=${f.dimension} onChange=${(v) => setF({ ...f, dimension: v })} options=${Object.entries(DIMENSIONS).map(([v, l]) => ({ value: v, label: l }))} disabled=${unit.in_use} />
      <//>
      <${Field} label=${'1 ' + (f.code || 'satuan') + ' = berapa ' + baseCode + '?'} error=${fields.factor}>
        <div class="input-group"><${DecimalInput} value=${f.factor} onInput=${(v) => setF({ ...f, factor: v })} disabled=${unit.in_use} invalid=${!!fields.factor} /><span class="addon">${baseCode}</span></div>
      <//>
      <${Switch} label="Aktif" checked=${f.status === 'active'} onChange=${(on) => setF({ ...f, status: on ? 'active' : 'inactive' })} />
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
  <//>`;
}
