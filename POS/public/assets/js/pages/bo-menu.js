// Backoffice: products, categories, variants, add-ons, BOM/recipes.
import { html, useState, useEffect, useApi, api, can, rupiah, qty, toast, toastError, errorFields, navigate, normalizeDecimal, ApiError } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, LinkButton, Badge, SearchBox, Select, Empty, Sheet, Field, Input, DecimalInput, MoneyInput, Textarea, Alert, Switch, Segmented, ConfirmSheet, PickerSheet, SubNav, Qty, MoveButtons } from '../ui.js';
import { useDraft, DraftNote, PhotoPick } from '../kit.js';

/** "Produk" = one item in the navigation; its parts are tabs. */
function MenuTabs({ on }) {
  return html`<${SubNav} items=${[
    { href: '#/bo/produk', label: 'Produk', on: on === 'produk' },
    { href: '#/bo/kategori', label: 'Kategori', on: on === 'kategori' },
    { href: '#/bo/addon', label: 'Add-on', on: on === 'addon' },
    { href: '#/bo/bom', label: 'Resep (BOM)', on: on === 'bom' },
  ]} />`;
}

// ================================================================ products

export function Products({ query }) {
  const [search, setSearch] = useState('');
  const [cat, setCat] = useState(query.category || '');
  const [archived, setArchived] = useState(false);
  const [create, setCreate] = useState(false);
  const cats = useApi('admin/categories');
  const { data, error, loading, reload } = useApi('admin/products', { search, category_id: cat, archived: archived ? 1 : undefined });
  return html`<div>
    <${PageHead} title="Produk" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => setCreate(true)}>Produk<//>`} />
    <${MenuTabs} on="produk" />
    <div class="toolbar">
      <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari produk…" />
      <div class="toolbar-row">
        <${Select} value=${cat} onChange=${setCat} placeholder="Semua kategori" options=${(cats.data || []).map((c) => ({ value: c.id, label: c.name }))} aria-label="Kategori" />
        <${Select} value=${archived ? '1' : ''} onChange=${(v) => setArchived(v === '1')} options=${[{ value: '', label: 'Produk aktif' }, { value: '1', label: 'Diarsipkan' }]} aria-label="Status" />
      </div>
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.length === 0 ? html`<${Empty} icon="grid" title="Belum ada produk" />` : html`
    <ul class="list card">${data.map((p) => html`<li><a class="list-item" href=${'#/bo/produk/' + p.id}>
      <div style="width:42px;height:42px;border-radius:10px;background:var(--brand-50);overflow:hidden;flex:none;display:flex;align-items:center;justify-content:center;font-weight:800;color:var(--brand-700)">
        ${p.photo ? html`<img src=${'uploads/products/' + p.photo} alt="" style="width:100%;height:100%;object-fit:cover" />` : p.name.slice(0, 1)}</div>
      <div class="grow">
        <div class="row-wrap" style="gap:6px;min-width:0"><span class="title">${p.name}</span>
          ${!p.is_available ? html`<${Badge} kind="danger">Habis<//>` : null}
          ${p.bom_missing ? html`<${Badge} kind="warning">BOM belum lengkap<//>` : null}
          ${p.is_featured ? html`<${Badge} kind="brand" plain>★ Populer<//>` : null}</div>
        <div class="meta">${p.category_name || 'Tanpa kategori'} · ${p.has_variants ? p.variant_count + ' variasi' : 'tanpa variasi'}</div>
        <b class="amount" style="display:block;margin-top:2px">${p.has_variants ? (p.min_price === p.max_price ? rupiah(p.min_price) : rupiah(p.min_price) + '–' + rupiah(p.max_price).replace('Rp', '')) : rupiah(p.price)}</b>
      </div>
      <${Icon} name="chevR" class="chev" />
    </a></li>`)}</ul>`}
    ${create ? html`<${ProductCreateSheet} categories=${cats.data || []} onClose=${() => setCreate(false)} onSaved=${(p) => navigate('/bo/produk/' + p.id)} />` : null}
  </div>`;
}

function ProductCreateSheet({ categories, onClose, onSaved }) {
  const [f, setF, draft] = useDraft('produk-baru', { name: '', category_id: '', has_variants: false, price: '', variants: [{ name: '', price: '' }] });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [similar, setSimilar] = useState(null);
  const fields = errorFields(err);
  const set = (p) => setF((x) => ({ ...x, ...p }));
  const save = async (confirmDuplicate = false) => {
    setBusy(true);
    setErr(null);
    try {
      const body = { ...f, category_id: f.category_id || null, confirm_duplicate: confirmDuplicate, variants: f.has_variants ? f.variants.filter((v) => v.name.trim()) : undefined };
      const p = await api('admin/products', { method: 'POST', body });
      draft.clear();
      onSaved(p);
    } catch (e) {
      setBusy(false);
      if (e instanceof ApiError && e.code === 'possible_duplicate') setSimilar(e.details.similar);
      else setErr(e);
    }
  };
  return html`<${Sheet} title="Produk baru" onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${() => save(false)}>Simpan<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Field} label="Nama produk" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="120" placeholder="Mis. Roti Bakar Cokelat" invalid=${!!fields.name} /><//>
      <${Field} label="Kategori" error=${fields.category_id}><${Select} value=${f.category_id} onChange=${(v) => set({ category_id: v })} placeholder="Tanpa kategori" options=${categories.filter((c) => c.status === 'active').map((c) => ({ value: c.id, label: c.name }))} /><//>
      <${Switch} label="Punya variasi (ukuran/rasa)" hint="Mis. Small, Medium, Large — masing-masing punya harga & BOM sendiri." checked=${f.has_variants} onChange=${(v) => set({ has_variants: v })} />
      ${f.has_variants ? html`<div class="stack-sm">
        ${f.variants.map((v, i) => html`<div class="grid-2" key=${i}>
          <${Input} value=${v.name} onInput=${(x) => set({ variants: f.variants.map((y, j) => (j === i ? { ...y, name: x } : y)) })} placeholder=${'Variasi ' + (i + 1) + ', mis. Small'} maxlength="80" />
          <${MoneyInput} value=${v.price} onInput=${(x) => set({ variants: f.variants.map((y, j) => (j === i ? { ...y, price: x } : y)) })} placeholder="Harga" />
        </div>`)}
        <${Button} size="sm" icon="plus" onClick=${() => set({ variants: [...f.variants, { name: '', price: '' }] })}>Tambah variasi<//>
        ${fields.variants || Object.keys(fields).find((k) => k.startsWith('variants.')) ? html`<div class="error">${fields.variants || fields[Object.keys(fields).find((k) => k.startsWith('variants.'))]}</div>` : null}
      </div>` : html`<${Field} label="Harga jual" error=${fields.price}><${MoneyInput} value=${f.price} onInput=${(v) => set({ price: v })} invalid=${!!fields.price} /><//>`}
      <p class="subtle">Setelah disimpan, Anda bisa menambahkan foto, BOM/resep, dan add-on.</p>
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
    ${similar ? html`<${ConfirmSheet} title="Produk mirip sudah ada" confirmLabel="Tetap simpan" onClose=${() => setSimilar(null)}
      message=${'Produk dengan nama mirip: ' + similar.map((s) => s.name).join(', ') + '. Simpan sebagai produk baru?'} onConfirm=${() => save(true)} />` : null}
  <//>`;
}

export function ProductEditor({ params }) {
  const { data, error, loading, reload } = useApi('admin/products/' + params.id);
  const cats = useApi('admin/categories');
  const groups = useApi('admin/addon-groups');
  const [tab, setTab] = useState('info');
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${PageHead} title="Produk" back="#/bo/produk" /><${ErrorBox} error=${error} onRetry=${reload} />`;
  const p = data;
  return html`<div class="stack-lg">
    <${PageHead} title=${p.name} subtitle=${p.status === 'archived' ? 'Diarsipkan' : p.has_variants ? p.variants.length + ' variasi' : rupiah(p.price)} back="#/bo/produk" />
    <${Segmented} value=${tab} onChange=${setTab} options=${[{ value: 'info', label: 'Info' }, { value: 'bom', label: p.has_variants ? 'Variasi & Resep' : 'Resep' }, { value: 'addon', label: 'Add-on' }]} />
    ${tab === 'info' ? html`<${ProductInfo} p=${p} categories=${cats.data || []} reload=${reload} />` : null}
    ${tab === 'bom' ? (p.has_variants ? html`<${VariantsPanel} p=${p} reload=${reload} />` : html`<${RecipeEditor} ownerType="product" ownerId=${p.id} title="Resep produk" initial=${p.recipe} onSaved=${reload} />`) : null}
    ${tab === 'addon' ? html`<${AddonPanel} p=${p} groups=${groups.data || []} reload=${reload} />` : null}
  </div>`;
}

function ProductInfo({ p, categories, reload }) {
  const [f, setF, draft] = useDraft('produk-' + p.id, { name: p.name, category_id: p.category_id ? String(p.category_id) : '', description: p.description || '', sku: p.sku || '', has_variants: p.has_variants, price: p.price ? p.price.split('.')[0] : '', is_featured: p.is_featured });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [confirm, setConfirm] = useState(null);
  const fields = errorFields(err);
  const set = (x) => setF((y) => ({ ...y, ...x }));
  const save = async (dup = false) => {
    setBusy(true);
    setErr(null);
    try { await api('admin/products/' + p.id, { method: 'PUT', body: { ...f, category_id: f.category_id || null, confirm_duplicate: dup } }); draft.clear(); toast('Produk disimpan.', 'success'); await reload(); }
    catch (e) { if (e instanceof ApiError && e.code === 'possible_duplicate') setConfirm({ kind: 'dup', similar: e.details.similar }); else setErr(e); }
    setBusy(false);
  };
  const photo = async (file, net) => {
    const fd = new FormData();
    fd.append('file', file);
    await api(`admin/products/${p.id}/photo`, { method: 'POST', form: fd, ...net });
    toast('Foto disimpan.', 'success');
    await reload();
  };
  const availability = async (on) => {
    await api(`admin/products/${p.id}/availability`, { method: 'PUT', body: { is_available: on } });
    toast(on ? p.name + ' bisa dijual lagi.' : p.name + ' ditandai Habis.', 'success');
    await reload();
  };
  return html`<div class="stack-lg">
    <section class="card card-pad stack">
      <${PhotoPick} src=${p.photo ? 'uploads/products/' + p.photo : null} alt=${p.name} size=${900} upload=${photo} label="Tambah foto" hint="Foto kotak, tampil di layar kasir." />
      <${Switch} label="Tersedia dijual" hint="Matikan untuk menandai Habis secara manual di layar kasir." checked=${p.is_available} onChange=${availability} />
    </section>
    <section class="card card-pad stack">
      <${DraftNote} draft=${draft} />
      <${Field} label="Nama produk" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="120" invalid=${!!fields.name} /><//>
      <div class="grid-2 collapse">
        <${Field} label="Kategori" error=${fields.category_id}><${Select} value=${f.category_id} onChange=${(v) => set({ category_id: v })} placeholder="Tanpa kategori" options=${categories.filter((c) => c.status === 'active' || String(c.id) === f.category_id).map((c) => ({ value: c.id, label: c.name }))} /><//>
        <${Field} label="SKU (opsional)" error=${fields.sku}><${Input} value=${f.sku} onInput=${(v) => set({ sku: v })} maxlength="40" /><//>
      </div>
      <${Switch} label="Punya variasi" hint=${f.has_variants ? 'Harga & BOM diatur per variasi.' : 'Satu harga & satu BOM.'} checked=${f.has_variants} onChange=${(v) => set({ has_variants: v })} />
      ${!f.has_variants ? html`<${Field} label="Harga jual" error=${fields.price}><${MoneyInput} value=${f.price} onInput=${(v) => set({ price: v })} invalid=${!!fields.price} /><//>` : null}
      ${fields.has_variants ? html`<${Alert} kind="danger">${fields.has_variants}<//>` : null}
      <${Field} label="Deskripsi (opsional)"><${Textarea} value=${f.description} onInput=${(v) => set({ description: v })} maxlength="500" /><//>
      <${Switch} label="Populer" hint="Nyalakan supaya produk ini otomatis paling atas di layar kasir." checked=${f.is_featured} onChange=${(v) => set({ is_featured: v })} />
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      <${Button} kind="primary" loading=${busy} onClick=${() => save(false)}>Simpan perubahan<//>
    </section>
    <${Button} kind=${p.status === 'active' ? 'danger' : ''} onClick=${() => setConfirm({ kind: 'archive' })}>${p.status === 'active' ? 'Arsipkan produk' : 'Aktifkan kembali'}<//>
    <p class="subtle">Produk yang diarsipkan tidak tampil di kasir. Riwayat transaksi tetap utuh.</p>
    ${confirm?.kind === 'dup' ? html`<${ConfirmSheet} title="Nama mirip produk lain" confirmLabel="Tetap simpan" message=${'Mirip dengan: ' + confirm.similar.map((s) => s.name).join(', ')} onClose=${() => setConfirm(null)} onConfirm=${() => save(true)} />` : null}
    ${confirm?.kind === 'archive' ? html`<${ConfirmSheet} title=${p.status === 'active' ? 'Arsipkan produk?' : 'Aktifkan produk?'} kind=${p.status === 'active' ? 'danger' : 'primary'} confirmLabel="Ya" onClose=${() => setConfirm(null)}
      onConfirm=${async () => { await api(`admin/products/${p.id}/${p.status === 'active' ? 'archive' : 'restore'}`, { method: 'POST' }); toast(p.status === 'active' ? 'Produk diarsipkan.' : 'Produk aktif lagi.', 'success'); await reload(); }} />` : null}
  </div>`;
}

function VariantsPanel({ p, reload }) {
  const [edit, setEdit] = useState(null);
  const [bom, setBom] = useState(null);
  return html`<div class="stack">
    <div class="between"><h2>Variasi</h2><${Button} size="sm" icon="plus" onClick=${() => setEdit({})}>Tambah variasi<//></div>
    <p class="subtle">Setiap variasi punya harga dan resep sendiri.</p>
    ${p.variants.length === 0 ? html`<${Empty} icon="layers" title="Belum ada variasi" />` : p.variants.map((v) => html`<section class="card" key=${v.id}>
      <div class="card-head">
        <div><b>${v.name}</b> <span class="muted num">${rupiah(v.price)}</span> ${v.status !== 'active' ? html`<${Badge} plain>Nonaktif<//>` : null}</div>
        <div class="row" style="gap:4px"><${Button} size="sm" kind="ghost" icon="edit" aria-label=${'Ubah ' + v.name} onClick=${() => setEdit(v)} /></div>
      </div>
      <div class="card-body stack-sm">
        ${v.recipe.length === 0 ? html`<${Alert} kind="warning">Resep belum diisi — stok tidak berkurang saat variasi ini terjual.<//>` : html`<ul class="list">${v.recipe.map((r) => html`<li class="between" style="padding:6px 0"><span class="grow wrap-anywhere">${r.name}</span><b><${Qty} value=${r.qty} unit=${r.unit} /></b></li>`)}</ul>`}
        ${can('bom.manage') ? html`<div><${Button} size="sm" icon="layers" onClick=${() => setBom(v)}>${v.recipe.length ? 'Ubah resep' : 'Isi resep'}<//></div>` : null}
      </div>
    </section>`)}
    ${edit ? html`<${VariantSheet} product=${p} variant=${edit} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); reload(); }} />` : null}
    ${bom ? html`<${Sheet} title=${'Resep ' + p.name + ' — ' + bom.name} wide onClose=${() => setBom(null)}><${RecipeEditor} ownerType="variant" ownerId=${bom.id} initial=${bom.recipe} onSaved=${() => { setBom(null); reload(); }} /><//>` : null}
  </div>`;
}

function VariantSheet({ product, variant, onClose, onSaved }) {
  const isNew = !variant.id;
  const [f, setF] = useState({ name: variant.name || '', price: variant.price ? variant.price.split('.')[0] : '', sku: variant.sku || '', status: variant.status || 'active' });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [archive, setArchive] = useState(false);
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    try {
      await api(isNew ? `admin/products/${product.id}/variants` : `admin/variants/${variant.id}`, { method: isNew ? 'POST' : 'PUT', body: f });
      toast('Variasi disimpan.', 'success');
      onSaved();
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Variasi baru' : 'Ubah variasi'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama variasi" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => setF({ ...f, name: v })} maxlength="80" placeholder="Mis. Large" invalid=${!!fields.name} /><//>
      <${Field} label="Harga jual" error=${fields.price}><${MoneyInput} value=${f.price} onInput=${(v) => setF({ ...f, price: v })} invalid=${!!fields.price} /><//>
      <${Field} label="SKU (opsional)"><${Input} value=${f.sku} onInput=${(v) => setF({ ...f, sku: v })} maxlength="40" /><//>
      <${Switch} label="Aktif" hint="Variasi nonaktif tidak muncul di kasir." checked=${f.status === 'active'} onChange=${(on) => setF({ ...f, status: on ? 'active' : 'inactive' })} />
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${!isNew ? html`<${Button} kind="danger" size="sm" onClick=${() => setArchive(true)}>Arsipkan variasi<//>` : null}
    </div>
    ${archive ? html`<${ConfirmSheet} title="Arsipkan variasi?" kind="danger" confirmLabel="Arsipkan" message="Variasi tidak bisa dijual lagi. Riwayat transaksi tetap utuh." onClose=${() => setArchive(false)}
      onConfirm=${async () => { await api(`admin/variants/${variant.id}/archive`, { method: 'POST' }); onSaved(); }} />` : null}
  <//>`;
}

function AddonPanel({ p, groups, reload }) {
  const fromCat = new Set(p.addon_preview.filter((g) => g.origin === 'category').map((g) => g.group_id));
  const [include, setInclude] = useState(p.overrides.include);
  const [exclude, setExclude] = useState(p.overrides.exclude);
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true);
    try { await api(`admin/products/${p.id}/addon-overrides`, { method: 'PUT', body: { include, exclude } }); toast('Pengaturan add-on disimpan.', 'success'); reload(); } catch (e) { toastError(e); }
    setBusy(false);
  };
  const active = groups.filter((g) => g.status === 'active');
  return html`<div class="stack-lg">
    <section class="card">
      <div class="card-head"><h3>Add-on yang berlaku sekarang</h3></div>
      ${p.addon_preview.filter((g) => g.applies).length === 0 ? html`<div class="card-body muted">Tidak ada add-on untuk produk ini.</div>` : html`<ul class="list">${p.addon_preview.filter((g) => g.applies).map((g) => html`<li class="card-body stack-sm">
        <div class="between"><b>${g.name}</b><${Badge} plain kind=${g.origin === 'category' ? 'info' : 'brand'}>${g.origin === 'category' ? 'dari kategori' : 'khusus produk'}<//></div>
        <div class="subtle">${g.rule} · ${g.addons.join(', ') || 'belum ada item'}</div>
      </li>`)}</ul>`}
    </section>
    <section class="card card-pad stack">
      <h3>Pengecualian untuk produk ini</h3>
      <p class="subtle">Grup dari kategori berlaku otomatis. Matikan grup tertentu, atau tambahkan grup khusus hanya untuk produk ini.</p>
      ${active.length === 0 ? html`<p class="muted">Belum ada grup add-on. Buat di menu Add-on.</p>` : active.map((g) => {
        const isCat = fromCat.has(g.id);
        const on = isCat ? !exclude.includes(g.id) : include.includes(g.id);
        return html`<${Switch} key=${g.id} label=${g.name} hint=${(isCat ? 'Dari kategori' : 'Tidak dari kategori') + ' · ' + g.rule}
          checked=${on} onChange=${(v) => {
            if (isCat) setExclude(v ? exclude.filter((x) => x !== g.id) : [...exclude, g.id]);
            else setInclude(v ? [...include, g.id] : include.filter((x) => x !== g.id));
          }} />`;
      })}
      <${Button} kind="primary" loading=${busy} onClick=${save}>Simpan & lihat hasil<//>
    </section>
  </div>`;
}

// ================================================================ recipe (BOM) editor

/** Edits the BOM of a product (without variants), a variant, or an add-on. Decimals like 0.25 are fine. */
export function RecipeEditor({ ownerType, ownerId, initial, onSaved, title }) {
  const items = useApi('admin/inventory-items');
  const [lines, setLines, draft] = useDraft('resep-' + ownerType + '-' + ownerId, () => (initial || []).map((r) => ({ inventory_item_id: r.inventory_item_id, qty: r.input_qty ?? (r.qty.includes('.') ? r.qty.replace(/0+$/, '').replace(/\.$/, '') : r.qty), unit_id: null, input_unit: r.input_unit })));
  const [pick, setPick] = useState(false);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const byId = Object.fromEntries((items.data || []).map((i) => [i.id, i]));
  useEffect(() => {
    if (!items.data) return;
    if (lines.some((l) => !l.unit_id)) setLines((ls) => ls.map((l) => {
      if (l.unit_id || !l.input_unit) return { ...l, unit_id: l.unit_id ?? byId[l.inventory_item_id]?.base_unit_id };
      const u = byId[l.inventory_item_id]?.units.find((x) => x.code === l.input_unit);
      return { ...l, unit_id: u?.id ?? byId[l.inventory_item_id]?.base_unit_id };
    }));
  }, [items.data]);
  if (!can('bom.manage')) return html`<${Alert} kind="info">Anda dapat melihat BOM, tetapi tidak dapat mengubahnya.<//>`;
  if (items.loading && !items.data) return html`<${Loading} rows="2" />`;
  if (items.error) return html`<${ErrorBox} error=${items.error} />`;

  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(`admin/recipes/${ownerType}/${ownerId}`, { method: 'PUT', body: { items: lines.map((l) => ({ inventory_item_id: l.inventory_item_id, qty: normalizeDecimal(l.qty) ?? l.qty, unit_id: l.unit_id })) } });
      draft.clear();
      toast('Resep disimpan.', 'success');
      await onSaved?.();
    } catch (e) { setErr(e); }
    setBusy(false);
  };

  return html`<div class="stack">
    ${title ? html`<h2>${title}</h2>` : null}
    <${DraftNote} draft=${draft} />
    <p class="subtle">Jumlah bahan untuk <b>1 porsi</b>. Boleh desimal (0,25 · 0,5 · 7,5).</p>
    ${lines.length === 0 ? html`<${Alert} kind="warning">Belum ada bahan. Tanpa resep, stok tidak berkurang saat terjual.<//>` : null}
    ${lines.map((l, i) => {
      const it = byId[l.inventory_item_id];
      const e = fields[`items.${i}.qty`] || fields[`items.${i}.unit_id`] || fields[`items.${i}.inventory_item_id`];
      return html`<div class=${'line-card stack-sm' + (e ? ' invalid' : '')} key=${l.inventory_item_id}>
        <div class="between"><b>${it?.name || 'Bahan #' + l.inventory_item_id}</b><${Button} size="sm" kind="ghost" icon="trash" aria-label="Hapus bahan" onClick=${() => setLines(lines.filter((_, j) => j !== i))} /></div>
        <div class="grid-2">
          <${DecimalInput} value=${l.qty} onInput=${(v) => setLines(lines.map((x, j) => (j === i ? { ...x, qty: v } : x)))} placeholder="0" aria-label=${'Jumlah ' + (it?.name || '')} />
          <${Select} value=${l.unit_id ?? ''} onChange=${(v) => setLines(lines.map((x, j) => (j === i ? { ...x, unit_id: Number(v) } : x)))} options=${(it?.units || []).map((u) => ({ value: u.id, label: u.code + (u.id === it.base_unit_id ? ' (dasar)' : '') }))} aria-label="Satuan" />
        </div>
        ${e ? html`<div class="error">${e}</div>` : html`<span class="subtle">Stok sekarang <${Qty} value=${it?.on_hand} unit=${it?.unit} /></span>`}
      </div>`;
    })}
    <${Button} icon="plus" onClick=${() => setPick(true)}>Tambah bahan<//>
    <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    <${Button} kind="primary" loading=${busy} onClick=${save}>Simpan resep<//>
    ${pick ? html`<${PickerSheet} title="Pilih bahan dari Inventory" items=${(items.data || []).filter((i) => !lines.some((l) => l.inventory_item_id === i.id)).map((i) => ({ ...i, label: i.name, meta: 'Satuan ' + i.unit + ' · stok ' + qty(i.on_hand) }))}
      emptyText="Bahan tidak ada. Tambahkan dulu di Inventory & Purchase → Master Bahan Baku." onClose=${() => setPick(false)}
      onPick=${(i) => { setLines([...lines, { inventory_item_id: i.id, qty: '', unit_id: i.base_unit_id }]); setPick(false); }} />` : null}
  </div>`;
}

export function BomOverview() {
  const { data, error, loading, reload } = useApi('admin/bom');
  const [edit, setEdit] = useState(null);
  const [q, setQ] = useState('');
  const hit = (s) => !q || String(s).toLowerCase().includes(q.toLowerCase());
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const missing = data.products.reduce((n, p) => n + (p.has_variants ? p.variants.filter((v) => !v.recipe.length).length : p.recipe.length ? 0 : 1), 0) + data.addons.filter((a) => !a.recipe.length).length;
  const row = (label, recipe, onEdit) => html`<li class="list-item static top">
    <div class="grow"><div class="title">${label}</div><div class="meta">${recipe.length ? recipe.map((r, i) => html`${i ? ' · ' : ''}${r.name} <${Qty} value=${r.qty} unit=${r.unit} />`) : html`<span style="color:var(--warning);font-weight:700">Resep kosong</span>`}</div></div>
    ${can('bom.manage') ? html`<${Button} size="sm" icon="edit" onClick=${onEdit}>Ubah<//>` : null}
  </li>`;
  return html`<div class="stack-lg">
    <div><${PageHead} title="Produk" /><${MenuTabs} on="bom" /></div>
    ${missing ? html`<${Alert} kind="warning">${missing} item belum punya resep — stok tidak berkurang saat item tersebut terjual.<//>` : html`<${Alert} kind="success">Semua produk, variasi, dan add-on aktif sudah punya resep.<//>`}
    <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari produk atau add-on…" />
    <section class="card"><div class="card-head"><h3>Produk & variasi</h3></div><ul class="list">
      ${data.products.filter((p) => hit(p.name) || (p.variants || []).some((v) => hit(v.name))).map((p) => p.has_variants
        ? p.variants.map((v) => row(p.name + ' — ' + v.name, v.recipe, () => setEdit({ type: 'variant', id: v.id, title: p.name + ' — ' + v.name, recipe: v.recipe })))
        : row(p.name, p.recipe, () => setEdit({ type: 'product', id: p.id, title: p.name, recipe: p.recipe })))}
    </ul></section>
    <section class="card"><div class="card-head"><h3>Add-on</h3></div><ul class="list">
      ${data.addons.filter((a) => hit(a.group_name + ' ' + a.name)).map((a) => row(a.group_name + ' / ' + a.name, a.recipe, () => setEdit({ type: 'addon', id: a.id, title: a.name, recipe: a.recipe })))}
    </ul></section>
    ${edit ? html`<${Sheet} title=${'Resep ' + edit.title} wide onClose=${() => setEdit(null)}><${RecipeEditor} ownerType=${edit.type} ownerId=${edit.id} initial=${edit.recipe} onSaved=${() => { setEdit(null); reload(); }} /><//>` : null}
  </div>`;
}

// ================================================================ categories

export function Categories() {
  const { data, error, loading, reload } = useApi('admin/categories');
  const groups = useApi('admin/addon-groups');
  const [edit, setEdit] = useState(null);
  const [del, setDel] = useState(null);
  const move = async (i, d) => {
    const ids = data.filter((c) => c.status === 'active').map((c) => c.id);
    const j = i + d;
    if (j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    await api('admin/categories/order', { method: 'PUT', body: { ids } });
    await reload();
  };
  const activeCount = (data || []).filter((c) => c.status === 'active').length;
  return html`<div>
    <${PageHead} title="Produk" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => setEdit({})}>Kategori<//>`} />
    <${MenuTabs} on="kategori" />
    <p class="subtle" style="margin-bottom:8px">Urutan di sini = urutan tab di layar kasir.</p>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.length === 0 ? html`<${Empty} icon="tag" title="Belum ada kategori" />` : html`
    <ul class="list card">${data.map((c, i) => html`<li class="list-item static">
      ${c.status === 'active' ? html`<${MoveButtons} name=${c.name} first=${i === 0} last=${i === activeCount - 1} onMove=${(d) => move(i, d)} />` : null}
      <div class="grow"><div class="title">${c.name}${c.status === 'archived' ? html` <${Badge} plain>Arsip<//>` : null}</div>
        <div class="meta">${c.product_count} produk · add-on: ${c.group_ids.map((g) => (groups.data || []).find((x) => x.id === g)?.name).filter(Boolean).join(', ') || '—'}</div></div>
      <${Button} size="sm" kind="ghost" icon="edit" aria-label=${'Ubah ' + c.name} onClick=${() => setEdit(c)} />
      ${c.product_count === 0 ? html`<${Button} size="sm" kind="ghost" icon="trash" aria-label=${'Hapus ' + c.name} onClick=${() => setDel(c)} />` : null}
    </li>`)}</ul>`}
    ${edit ? html`<${CategorySheet} cat=${edit} groups=${groups.data || []} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); reload(); }} />` : null}
    ${del ? html`<${ConfirmSheet} title=${'Hapus ' + del.name + '?'} kind="danger" confirmLabel="Hapus" onClose=${() => setDel(null)} onConfirm=${async () => { await api('admin/categories/' + del.id, { method: 'DELETE' }); reload(); }} />` : null}
  </div>`;
}

function CategorySheet({ cat, groups, onClose, onSaved }) {
  const isNew = !cat.id;
  const [name, setName] = useState(cat.name || '');
  const [sel, setSel] = useState(cat.group_ids || []);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    try {
      const r = await api(isNew ? 'admin/categories' : 'admin/categories/' + cat.id, { method: isNew ? 'POST' : 'PUT', body: { name } });
      await api(`admin/categories/${r.id}/addon-groups`, { method: 'PUT', body: { group_ids: sel } });
      toast('Kategori disimpan.', 'success');
      onSaved();
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Kategori baru' : 'Ubah kategori'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama kategori" error=${fields.name}><${Input} value=${name} onInput=${setName} maxlength="80" placeholder="Mis. Roti Bakar" invalid=${!!fields.name} /><//>
      <div class="stack-sm"><b>Grup add-on untuk semua produk di kategori ini</b>
        ${groups.filter((g) => g.status === 'active').map((g) => html`<label class="check"><input type="checkbox" checked=${sel.includes(g.id)} onChange=${(e) => setSel(e.currentTarget.checked ? [...sel, g.id] : sel.filter((x) => x !== g.id))} />${g.name} <span class="subtle">· ${g.rule}</span></label>`)}
        ${groups.length === 0 ? html`<p class="subtle">Belum ada grup add-on.</p>` : null}</div>
      ${!isNew ? html`<${Button} size="sm" kind=${cat.status === 'active' ? 'danger' : ''} onClick=${async () => { await api(`admin/categories/${cat.id}/${cat.status === 'active' ? 'archive' : 'restore'}`, { method: 'POST' }); onSaved(); }}>${cat.status === 'active' ? 'Arsipkan kategori' : 'Aktifkan kembali'}<//>` : null}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
  <//>`;
}

export function VariantsOverview() {
  const { data, error, loading, reload } = useApi('admin/products');
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const list = data.filter((p) => p.has_variants);
  return html`<div>
    <div><${PageHead} title="Produk" /><${MenuTabs} on="produk" /></div>
    ${list.length === 0 ? html`<${Empty} icon="layers" title="Belum ada produk bervariasi" />` : html`<ul class="list card">${list.map((p) => html`<li><a class="list-item" href=${'#/bo/produk/' + p.id}>
      <div class="grow"><div class="title">${p.name}</div><div class="meta">${p.variant_count} variasi · ${rupiah(p.min_price)} – ${rupiah(p.max_price)}${p.bom_missing ? ' · ada variasi tanpa BOM' : ''}</div></div>
      <${Icon} name="chevR" class="chev" /></a></li>`)}</ul>`}
  </div>`;
}

// ================================================================ add-on groups

export function AddonGroups() {
  const { data, error, loading, reload } = useApi('admin/addon-groups');
  const cats = useApi('admin/categories');
  const [edit, setEdit] = useState(null);
  const [item, setItem] = useState(null);
  const [bom, setBom] = useState(null);
  const activeCats = (cats.data || []).filter((c) => c.status === 'active');

  const toggleCat = async (g, cid, on) => {
    const ids = on ? [...g.category_ids, cid] : g.category_ids.filter((x) => x !== cid);
    await api(`admin/addon-groups/${g.id}/categories`, { method: 'PUT', body: { category_ids: ids } });
    await reload();
  };

  return html`<div class="stack-lg">
    <div><${PageHead} title="Produk" actions=${html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => setEdit({})}>Grup add-on<//>`} />
    <${MenuTabs} on="addon" /></div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
    ${data.length === 0 ? html`<${Empty} icon="layers" title="Belum ada grup add-on">Contoh: Tambahan Topping, Pilih Saus.<//>` : data.map((g) => html`<section class="card" key=${g.id}>
      <div class="card-head">
        <div><b>${g.name}</b>${g.status === 'archived' ? html` <${Badge} plain>Arsip<//>` : null}<div class="subtle">${g.rule}${g.included_products.length ? ' · khusus: ' + g.included_products.map((p) => p.name).join(', ') : ''}${g.excluded_products.length ? ' · dikecualikan: ' + g.excluded_products.map((p) => p.name).join(', ') : ''}</div></div>
        <${Button} size="sm" kind="ghost" icon="edit" aria-label=${'Ubah ' + g.name} onClick=${() => setEdit(g)} />
      </div>
      ${g.status === 'active' && activeCats.length ? html`<div class="card-body stack-sm" style="border-bottom:1px solid var(--line)">
        <span class="subtle">Berlaku untuk kategori (ketuk untuk memilih):</span>
        <div class="row-wrap">${activeCats.map((c) => {
          const on = g.category_ids.includes(c.id);
          return html`<${Button} size="sm" class=${'chip' + (on ? ' active' : '')} aria-pressed=${on} onClick=${() => toggleCat(g, c.id, !on)}>${on ? '✓ ' : ''}${c.name}<//>`;
        })}</div>
      </div>` : null}
      <ul class="list">${g.addons.map((a) => html`<li class="list-item static">
        <div class="grow"><div class="title">${a.name}${a.status !== 'active' ? html` <${Badge} plain>Nonaktif<//>` : null}</div>
          <div class="meta">+${rupiah(a.price)}${a.max_qty > 1 ? ' · maks ' + a.max_qty + '× per porsi' : ''}${a.has_bom ? '' : ' · resep kosong'}</div></div>
        ${can('bom.manage') ? html`<${Button} size="sm" icon="layers" onClick=${() => setBom(a)}>Resep<//>` : null}
        <${Button} size="sm" kind="ghost" icon="edit" aria-label=${'Ubah ' + a.name} onClick=${() => setItem({ group: g, addon: a })} />
      </li>`)}</ul>
      <div class="card-foot"><${Button} size="sm" icon="plus" onClick=${() => setItem({ group: g, addon: {} })}>Tambah pilihan<//></div>
    </section>`)}`}
    ${edit ? html`<${GroupSheet} group=${edit} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); reload(); }} />` : null}
    ${item ? html`<${AddonSheet} group=${item.group} addon=${item.addon} onClose=${() => setItem(null)} onSaved=${() => { setItem(null); reload(); }} />` : null}
    ${bom ? html`<${BomSheet} addon=${bom} onClose=${() => setBom(null)} onSaved=${() => { setBom(null); reload(); }} />` : null}
  </div>`;
}

function BomSheet({ addon, onClose, onSaved }) {
  const r = useApi(`admin/recipes/addon/${addon.id}`);
  return html`<${Sheet} title=${'Resep add-on ' + addon.name} wide onClose=${onClose}>
    ${r.loading ? html`<${Loading} rows="2" />` : r.error ? html`<${ErrorBox} error=${r.error} />` : html`<${RecipeEditor} ownerType="addon" ownerId=${addon.id} initial=${r.data.items} onSaved=${onSaved} />`}
  <//>`;
}

function GroupSheet({ group, onClose, onSaved }) {
  const isNew = !group.id;
  const [f, setF] = useState({ name: group.name || '', selection: group.selection || 'multiple', is_required: !!group.is_required, min_select: group.min_select || 0, max_select: group.max_select || 0 });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const set = (x) => setF((y) => ({ ...y, ...x }));
  const save = async () => {
    setBusy(true);
    try { await api(isNew ? 'admin/addon-groups' : 'admin/addon-groups/' + group.id, { method: isNew ? 'POST' : 'PUT', body: f }); toast('Grup disimpan.', 'success'); onSaved(); } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Grup add-on baru' : 'Ubah grup'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama grup" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} maxlength="80" placeholder="Mis. Tambahan Topping" invalid=${!!fields.name} /><//>
      <${Field} label="Jenis pilihan"><${Segmented} value=${f.selection} onChange=${(v) => set({ selection: v })} options=${[{ value: 'single', label: 'Pilih satu' }, { value: 'multiple', label: 'Boleh banyak' }]} /><//>
      <${Switch} label="Wajib dipilih" hint="Kasir harus memilih sebelum menambahkan ke keranjang." checked=${f.is_required} onChange=${(v) => set({ is_required: v })} />
      ${f.selection === 'multiple' ? html`<div class="grid-2">
        <${Field} label="Minimum pilihan" error=${fields.min_select}><${Input} type="number" inputmode="numeric" min="0" value=${f.min_select} onInput=${(v) => set({ min_select: Number(v) || 0 })} /><//>
        <${Field} label="Maksimum pilihan" hint="0 = tanpa batas"><${Input} type="number" inputmode="numeric" min="0" value=${f.max_select} onInput=${(v) => set({ max_select: Number(v) || 0 })} /><//>
      </div>` : null}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${!isNew ? html`<${Button} size="sm" kind=${group.status === 'active' ? 'danger' : ''} onClick=${async () => { await api(`admin/addon-groups/${group.id}/${group.status === 'active' ? 'archive' : 'restore'}`, { method: 'POST' }); onSaved(); }}>${group.status === 'active' ? 'Arsipkan grup' : 'Aktifkan kembali'}<//>` : null}
    </div>
  <//>`;
}

function AddonSheet({ group, addon, onClose, onSaved }) {
  const isNew = !addon.id;
  const [f, setF] = useState({ name: addon.name || '', price: addon.price ? addon.price.split('.')[0] : '', max_qty: addon.max_qty || 1, status: addon.status || 'active' });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    try { await api(isNew ? `admin/addon-groups/${group.id}/addons` : 'admin/addons/' + addon.id, { method: isNew ? 'POST' : 'PUT', body: { ...f, price: f.price || '0' } }); toast('Add-on disimpan.', 'success'); onSaved(); } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${(isNew ? 'Pilihan baru di ' : 'Ubah pilihan di ') + group.name} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => setF({ ...f, name: v })} maxlength="80" placeholder="Mis. Keju Ekstra" invalid=${!!fields.name} /><//>
      <${Field} label="Harga tambahan" error=${fields.price}><${MoneyInput} value=${f.price} onInput=${(v) => setF({ ...f, price: v })} placeholder="0" /><//>
      <${Field} label="Batas jumlah per porsi" hint="Mis. 2 = pelanggan boleh minta Keju Ekstra 2×."><${Input} type="number" inputmode="numeric" min="1" max="20" value=${f.max_qty} onInput=${(v) => setF({ ...f, max_qty: Math.max(1, Number(v) || 1) })} /><//>
      <${Switch} label="Aktif" checked=${f.status === 'active'} onChange=${(on) => setF({ ...f, status: on ? 'active' : 'inactive' })} />
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${!isNew ? html`<${Button} size="sm" kind="danger" onClick=${async () => { await api(`admin/addons/${addon.id}/archive`, { method: 'POST' }); onSaved(); }}>Arsipkan pilihan<//>` : null}
    </div>
  <//>`;
}
