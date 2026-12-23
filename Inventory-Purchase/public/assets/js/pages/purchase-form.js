import { html, useState, useEffect, useMemo, useRef, useApi, api, can, rupiah, qty, todayLocal, toast, errorFields, navigate, normalizeDecimal, dec, uid, ApiError } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, Field, Input, DecimalInput, MoneyInput, Select, Textarea, Alert, PickerSheet, Empty, MoreMenu, ConfirmSheet, Qty } from '../ui.js';
import { useDraft, DraftNote, Fold, CameraButton, shrinkPhoto } from '../kit.js';
import { sendReceipt } from './purchases.js';

function emptyForm() {
  return { purchase_date: todayLocal(), supplier_id: '', store_name: '', unregistered: false, invoice_no: '', notes: '', extra_cost: '', discount: '', lines: [] };
}

/** Photo of the paper receipt: straight from the camera, or a picture already on the phone. */
function ReceiptPhoto({ photo, onPick, exists }) {
  const input = useRef(null);
  const [url, setUrl] = useState(null);
  useEffect(() => {
    if (!photo) { setUrl(null); return undefined; }
    const u = URL.createObjectURL(photo);
    setUrl(u);
    return () => URL.revokeObjectURL(u);
  }, [photo]);
  const fromGallery = async (file) => {
    if (!file) return;
    try { onPick(await shrinkPhoto(file, 1800, 0.85)); } catch (e) { toast(e.message, 'error'); }
  };
  return html`<div class="stack-sm">
    ${url ? html`<img src=${url} alt="Foto nota" style="max-width:180px;max-height:220px;border-radius:10px;border:1px solid var(--line)" />` : exists ? html`<span class="subtle">Foto nota sudah ada. Foto baru akan menggantinya.</span>` : null}
    <div class="row-wrap">
      <${CameraButton} label=${photo ? 'Foto ulang' : 'Foto nota'} title="Foto nota" hint="Pastikan tulisan di nota terbaca" upload=${async (file) => { onPick(file); }} />
      <${Button} icon="image" onClick=${() => { input.current?.click(); }}>Dari galeri<//>
      ${photo ? html`<${Button} kind="ghost" onClick=${() => { onPick(null); }}>Hapus<//>` : null}
    </div>
    <input ref=${input} type="file" accept="image/*" hidden onChange=${(e) => { const f = e.currentTarget.files?.[0]; e.currentTarget.value = ''; fromGallery(f); }} />
  </div>`;
}

/**
 * INPUT PEMBELIAN — the actual purchase. It can start from a Request Order (?ro=ID): the plan fills
 * the form, the user corrects quantities, prices and units to what was really bought.
 * Stock changes only when the goods are received: at once with "Simpan & masukkan ke stok" (Admin/Owner),
 * or after the Admin confirms receipt (Staff: "Kirim ke Admin").
 */
export function PurchaseForm({ params, query = {} }) {
  const editing = !!params.id;
  const roId = !editing && query.ro ? query.ro : null;
  const lookups = useApi('lookups');
  const existing = useApi(editing ? 'purchases/' + params.id : null);
  const ro = useApi(roId ? 'request-orders/' + roId : null);
  // A new purchase is kept on this device until it is sent; an edit always starts from the server's version.
  const loaded = useState(null);
  const local = useDraft(roId ? 'pembelian-ro-' + roId : 'pembelian-baru', emptyForm);
  const useLocal = !editing && (!roId || !!local[2].restoredAt);
  const [form, setForm] = useLocal ? local : loaded;
  const draft = useLocal ? local[2] : null;
  const [picker, setPicker] = useState(null);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState('');
  const [photo, setPhoto] = useState(null);
  const [dups, setDups] = useState([]);
  const [dupConfirm, setDupConfirm] = useState(null);
  const [key] = useState(uid());

  useEffect(() => {
    if (!editing || !existing.data || form) return;
    const p = existing.data;
    setForm({
      purchase_date: p.purchase_date, supplier_id: p.supplier_id ? String(p.supplier_id) : '', store_name: p.store_name || '',
      unregistered: !p.supplier_id && !!p.store_name, invoice_no: p.invoice_no || '', notes: p.notes || '',
      extra_cost: p.extra_cost === '0' ? '' : p.extra_cost, discount: p.discount === '0' ? '' : p.discount,
      lines: p.lines.map((l) => ({ item_id: l.item_id, unit_ref: l.unit_ref, qty: l.qty, unit_price: l.unit_price.split('.')[0], notes: l.notes || '' })),
      version: p.version,
    });
  }, [existing.data]);
  // Stage 2 of a Request Order: start from the plan.
  useEffect(() => {
    if (!roId || !ro.data || form) return;
    const r = ro.data;
    loaded[1]({
      ...emptyForm(), supplier_id: r.supplier_id ? String(r.supplier_id) : '', store_name: r.store_name || '',
      unregistered: !r.supplier_id && !!r.store_name, notes: r.notes || '',
      lines: r.lines.map((l) => ({ item_id: l.item_id, unit_ref: l.unit_ref, qty: l.qty, unit_price: l.est_price.split('.')[0], notes: l.notes || '' })),
    });
  }, [ro.data]);
  useEffect(() => {
    if (!form || !form.invoice_no.trim() || (!form.supplier_id && !form.store_name.trim())) { setDups([]); return; }
    const t = setTimeout(() => {
      api('purchases/check-invoice', { query: { supplier_id: form.supplier_id || undefined, store_name: form.supplier_id ? undefined : form.store_name, invoice_no: form.invoice_no, purchase_date: form.purchase_date, exclude_id: params.id } })
        .then((r) => setDups(r.duplicates)).catch(() => setDups([]));
    }, 500);
    return () => clearTimeout(t);
  }, [form?.invoice_no, form?.supplier_id, form?.store_name, form?.purchase_date]);

  const items = lookups.data?.items || [];
  const itemById = useMemo(() => Object.fromEntries(items.map((i) => [i.id, i])), [items]);
  const plan = useMemo(() => Object.fromEntries((ro.data?.lines || []).map((l) => [l.item_id, l])), [ro.data]);

  if (lookups.loading || (editing && existing.loading) || (roId && ro.loading) || !form) {
    const e = lookups.error || existing.error || ro.error;
    return e ? html`<${PageHead} title="Input Pembelian" back="#/beli" /><${ErrorBox} error=${e} />` : html`<${Loading} />`;
  }
  if (editing && existing.data && !existing.data.can.edit) {
    return html`<${PageHead} title="Ubah pembelian" back=${'#/beli/' + params.id} /><${Alert} kind="warning">Pembelian ini sudah tidak dapat diubah.<//>`;
  }
  if (roId && ro.data && !ro.data.can.purchase) {
    return html`<${PageHead} title="Input Pembelian" back=${'#/ro/' + roId} /><${Alert} kind="warning">Request Order ${ro.data.number} sudah diproses atau dibatalkan.<//>`;
  }

  const fields = errorFields(err);
  const set = (patch) => setForm((f) => ({ ...f, ...patch }));
  const setLine = (i, patch) => setForm((f) => ({ ...f, lines: f.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) }));
  const removeLine = (i) => setForm((f) => ({ ...f, lines: f.lines.filter((_, j) => j !== i) }));
  const lineError = (i, k) => fields[`lines.${i}.${k}`];
  const receiver = can('purchase.receive');
  const isDraftish = !editing || ['draft', 'returned'].includes(existing.data?.status);

  // The supplier's own list: standard unit and price. Other items can still be bought there.
  const supplier = form.unregistered ? null : (lookups.data.suppliers || []).find((x) => String(x.id) === String(form.supplier_id));
  const linkOf = (id) => supplier?.items.find((x) => x.item_id === id);

  const pickItem = (item) => {
    const target = picker.line;
    setPicker(null);
    const dupIndex = form.lines.findIndex((l, j) => l.item_id === item.id && j !== target);
    if (dupIndex >= 0) { toast(item.name + ' sudah ada di daftar (baris ' + (dupIndex + 1) + ').', 'error'); return; }
    const base = item.units.find((u) => u.is_base) || item.units[0];
    const link = linkOf(item.id);
    const fresh = { item_id: item.id, unit_ref: link && item.units.some((u) => u.ref === link.unit_ref) ? link.unit_ref : base?.ref || '', unit_price: link?.price ? String(Math.round(Number(link.price))) : '' };
    if (target === 'new') set({ lines: [...form.lines, { ...fresh, qty: '', notes: '' }] });
    else setLine(target, fresh);
  };

  const lineCalc = (l) => {
    const item = itemById[l.item_id];
    const unit = item?.units.find((u) => u.ref === l.unit_ref);
    const n = normalizeDecimal(l.qty);
    const sub = n !== null && l.unit_price !== '' ? dec.mul(n, l.unit_price || '0', 2) : null;
    const base = n !== null && unit ? dec.mul(n, unit.factor) : null;
    return { item, unit, sub, base };
  };
  const subtotal = form.lines.reduce((s, l) => dec.add(s, lineCalc(l).sub || '0'), '0');
  const total = dec.sub(dec.add(subtotal, form.extra_cost || '0'), form.discount || '0');
  const dropped = ro.data ? ro.data.lines.filter((pl) => !form.lines.some((l) => l.item_id === pl.item_id)) : [];
  const extrasOpen = !!(form.invoice_no || form.extra_cost || form.discount || form.notes || photo || fields.invoice_no || fields.discount || fields.extra_cost);

  const payload = (action, confirmDuplicate) => ({
    action,
    request_order_id: roId ? Number(roId) : undefined,
    idempotency_key: action === 'receive' ? key : undefined,
    request_key: editing ? undefined : key, // the same form sent twice gives one purchase
    confirm_duplicate: confirmDuplicate || undefined,
    purchase_date: form.purchase_date,
    supplier_id: form.unregistered ? null : form.supplier_id || null,
    store_name: form.unregistered ? form.store_name : null,
    invoice_no: form.invoice_no,
    notes: form.notes,
    extra_cost: form.extra_cost || '0',
    discount: form.discount || '0',
    lines: form.lines.map((l) => ({ item_id: l.item_id, unit_ref: l.unit_ref, qty: normalizeDecimal(l.qty) ?? l.qty, unit_price: l.unit_price || '0', notes: l.notes })),
    version: form.version,
  });

  const save = async (action, confirmDuplicate = false) => {
    setBusy(action);
    setErr(null);
    try {
      let p;
      if (editing) {
        p = await api('purchases/' + params.id, { method: 'PUT', body: payload('draft') });
        if (action === 'submit' && p.can.submit) p = await api(`purchases/${p.id}/submit`, { method: 'POST' });
      } else {
        p = await api('purchases', { method: 'POST', body: payload(action, confirmDuplicate) });
      }
      if (photo) sendReceipt(p.id, photo); // goes on in the background; the purchase page shows how far it is
      draft?.clear();
      toast(action === 'receive' ? `Pembelian ${p.number} disimpan. Stok sudah bertambah.` : action === 'submit' ? `Pembelian ${p.number} dikirim ke Admin.` : `Draft ${p.number} disimpan.`, 'success');
      navigate('/beli/' + p.id);
    } catch (e) {
      setBusy('');
      if (e instanceof ApiError && e.code === 'duplicate_invoice') { setDupConfirm({ action, list: e.details.duplicates || [] }); return; }
      setErr(e);
      if (!(e instanceof ApiError) || e.status !== 422) window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  };

  const supplierOptions = (lookups.data.suppliers || []).map((s) => ({ value: s.id, label: s.name }));
  const title = editing ? 'Ubah pembelian ' + (existing.data?.number || '') : 'Input Pembelian';

  return html`<div class="stack-lg">
    <${PageHead} title=${title} back=${editing ? '#/beli/' + params.id : roId ? '#/ro/' + roId : '#/beli'} />
    ${ro.data ? html`<${Alert} kind="info"><b>Dari Request Order ${ro.data.number}</b> · estimasi ${rupiah(ro.data.est_total)}. Sesuaikan jumlah dan harga dengan yang <b>benar-benar dibeli</b>.<//>` : null}
    <${DraftNote} draft=${draft} />
    ${editing && existing.data?.review_note && existing.data.status === 'returned' ? html`<${Alert} kind="warning"><b>Catatan Admin:</b> ${existing.data.review_note}<//>` : null}
    ${err && (!(err instanceof ApiError) || err.status !== 422) ? html`<${ErrorBox} error=${err} />` : null}
    ${err instanceof ApiError && err.status === 422 ? html`<${Alert} kind="danger">${fields.lines || 'Periksa kembali isian yang ditandai merah.'}<//>` : null}

    <section class="card card-pad stack">
      <div class="grid-2 collapse">
        <${Field} label="Tanggal beli" error=${fields.purchase_date}>
          <${Input} type="date" value=${form.purchase_date} max=${todayLocal()} onInput=${(v) => set({ purchase_date: v })} invalid=${!!fields.purchase_date} />
        <//>
        ${!form.unregistered ? html`<${Field} label="Supplier" error=${fields.supplier_id}>
          <button type="button" class=${'input between ' + (fields.supplier_id ? 'invalid' : '')} style="text-align:left;cursor:pointer" onClick=${() => setPicker({ supplier: true })}>
            <span class=${'ellipsis ' + (form.supplier_id ? '' : 'muted')}>${supplierOptions.find((s) => String(s.value) === String(form.supplier_id))?.label || 'Pilih supplier…'}</span><${Icon} name="chevD" size="18" />
          </button>
        <//>` : html`<${Field} label="Nama toko" error=${fields.store_name || fields.supplier_id}>
          <${Input} value=${form.store_name} onInput=${(v) => set({ store_name: v })} maxlength="120" placeholder="Mis. Pasar Sentral" invalid=${!!(fields.store_name || fields.supplier_id)} />
        <//>`}
      </div>
      ${lookups.data.allow_unregistered_store ? html`<label class="check"><input type="checkbox" checked=${form.unregistered} onChange=${(e) => set({ unregistered: e.currentTarget.checked })} />Toko belum terdaftar sebagai supplier</label>` : null}
    </section>

    <section class="stack">
      <div class="between"><h2>Bahan yang dibeli</h2><span class="subtle">${form.lines.length} bahan</span></div>
      ${form.lines.length === 0 ? html`<div class="card"><${Empty} icon="cart" title="Belum ada bahan">Tekan "Tambah bahan".<//></div>` : null}
      ${form.lines.map((l, i) => {
        const c = lineCalc(l);
        const pl = plan[l.item_id];
        const planChanged = pl && (pl.unit_ref !== l.unit_ref || dec.cmp(pl.qty, normalizeDecimal(l.qty) || '0') !== 0 || dec.cmp(pl.est_price, l.unit_price || '0') !== 0);
        const bad = Object.keys(fields).some((k) => k.startsWith(`lines.${i}.`));
        return html`<div class=${'line-card stack-sm' + (bad ? ' invalid' : '')} key=${i}>
          <div class="between">
            <button type="button" class="grow" style="background:none;border:0;padding:0;text-align:left;cursor:pointer;min-width:0" onClick=${() => setPicker({ line: i })}>
              <div class="title wrap-anywhere" style="font-weight:700">${c.item?.name || 'Pilih bahan…'}</div>
            </button>
            <${Button} kind="ghost" size="sm" class="btn-icon" icon="trash" aria-label=${'Hapus ' + (c.item?.name || 'baris')} onClick=${() => removeLine(i)} />
          </div>
          ${pl ? html`<div class=${'plan' + (planChanged ? ' diff' : '')}>Rencana: <${Qty} value=${pl.qty} unit=${pl.unit_label} /> × <span class="qty-u">${rupiah(pl.est_price)}</span>${planChanged ? ' · diubah' : ''}</div>` : roId ? html`<div class="plan diff">Tidak ada di rencana</div>` : null}
          ${lineError(i, 'item_id') ? html`<div class="error">${lineError(i, 'item_id')}</div>` : null}
          <div class="grid-2">
            <${Field} label="Jumlah" error=${lineError(i, 'qty')}>
              <${DecimalInput} value=${l.qty} onInput=${(v) => setLine(i, { qty: v })} placeholder="0" invalid=${!!lineError(i, 'qty')} aria-label=${'Jumlah ' + (c.item?.name || '')} />
            <//>
            <${Field} label="Satuan" error=${lineError(i, 'unit_ref')}>
              <${Select} value=${l.unit_ref} onChange=${(v) => setLine(i, { unit_ref: v })} options=${(c.item?.units || []).map((u) => ({ value: u.ref, label: u.label }))} invalid=${!!lineError(i, 'unit_ref')} />
            <//>
          </div>
          <div class="grid-2" style="align-items:end">
            <${Field} label=${'Harga / ' + (c.unit?.label || 'satuan')} error=${lineError(i, 'unit_price')}>
              <${MoneyInput} value=${l.unit_price} onInput=${(v) => setLine(i, { unit_price: v })} placeholder="0" invalid=${!!lineError(i, 'unit_price')} />
            <//>
            <div class="right" style="padding-bottom:6px">
              <div class="amount qty-u">${c.sub !== null ? rupiah(c.sub) : '—'}</div>
              ${c.base && c.unit && !c.unit.is_base ? html`<div class="subtle">= <${Qty} value=${c.base} unit=${c.item.unit} /></div>` : null}
            </div>
          </div>
        </div>`;
      })}
      ${dropped.length ? html`<${Alert} kind="warning">Tidak dibeli (ada di rencana): ${dropped.map((d) => d.item_name).join(', ')}.<//>` : null}
      <${Button} block icon="plus" onClick=${() => setPicker({ line: 'new' })} disabled=${items.length === 0}>Tambah bahan<//>
      ${items.length === 0 ? html`<p class="subtle">Belum ada bahan baku aktif. Minta Admin menambahkannya di Data Master.</p>` : null}
    </section>

    <${Fold} title="Nota, ongkir, diskon, foto" hint=${photo ? 'Foto nota sudah dipilih' : 'Tidak wajib diisi'} icon="receipt" open=${extrasOpen}>
      <div class="stack">
        <${Field} label="Nomor nota" error=${fields.invoice_no}><${Input} value=${form.invoice_no} onInput=${(v) => set({ invoice_no: v })} maxlength="60" placeholder="Mis. INV-0012" /><//>
        ${dups.length ? html`<${Alert} kind="warning"><b>Nomor nota ini sudah pernah dicatat</b> (${dups.map((d) => d.number + ' · ' + d.status_label).join(', ')}). Pastikan bukan nota yang sama.<//>` : null}
        <div class="grid-2">
          <${Field} label="Ongkir / biaya lain" error=${fields.extra_cost}><${MoneyInput} value=${form.extra_cost} onInput=${(v) => set({ extra_cost: v })} placeholder="0" /><//>
          <${Field} label="Diskon" error=${fields.discount}><${MoneyInput} value=${form.discount} onInput=${(v) => set({ discount: v })} placeholder="0" invalid=${!!fields.discount} /><//>
        </div>
        <${Field} label="Catatan"><${Textarea} value=${form.notes} onInput=${(v) => set({ notes: v })} maxlength="1000" placeholder="Mis. dibayar tunai, sisa barang menyusul" /><//>
        <${Field} label="Foto nota" error=${fields.file}>
          <${ReceiptPhoto} photo=${photo} onPick=${setPhoto} exists=${editing && existing.data?.has_receipt} />
        <//>
      </div>
    <//>

    <div class="sticky-foot">
      <div class="between"><span class="muted">Total pembelian${ro.data ? html` <span class="subtle">(estimasi ${rupiah(ro.data.est_total)})</span>` : null}</span><b class="qty-u" style="font-size:19px">${rupiah(total)}</b></div>
      ${!isDraftish ? html`<${Button} kind="primary" icon="check" loading=${busy === 'draft'} disabled=${!!busy || form.lines.length === 0} onClick=${() => save('draft')}>Simpan perubahan<//>`
        : receiver && !editing ? html`<div class="btn-row">
          <${Button} kind="success" icon="box" loading=${busy === 'receive'} disabled=${!!busy || form.lines.length === 0} onClick=${() => save('receive')}>Simpan & masukkan ke stok<//>
          <${MoreMenu} iconOnly items=${[
            { label: 'Simpan, barang belum datang', icon: 'clock', onClick: () => save('submit') },
            { label: 'Simpan sebagai draft', icon: 'file', onClick: () => save('draft') },
          ]} />
        </div>` : html`<div class="btn-row">
          <${Button} kind="primary" icon="check" loading=${busy === 'submit'} disabled=${!!busy || form.lines.length === 0} onClick=${() => save('submit')}>Kirim ke Admin<//>
          <${Button} loading=${busy === 'draft'} disabled=${!!busy} onClick=${() => save('draft')}>Simpan draft<//>
        </div>`}
      ${receiver && !editing && isDraftish ? html`<p class="subtle" style="margin:0">Stok bertambah sesuai jumlah di atas. Jika barang datang sebagian, pilih "Lainnya → Simpan, barang belum datang" lalu terima barang nanti.</p>`
        : !receiver ? html`<p class="subtle" style="margin:0">Stok bertambah setelah Admin mengonfirmasi barang diterima.</p>` : null}
    </div>

    ${dupConfirm ? html`<${ConfirmSheet} title="Nomor nota sama" confirmLabel="Sudah saya periksa, lanjutkan"
      message=${'Nota ini sama dengan: ' + dupConfirm.list.map((d) => d.number + ' (' + d.status_label + ')').join(', ') + '. Lanjutkan hanya jika ini memang pembelian berbeda.'}
      onClose=${() => setDupConfirm(null)} onConfirm=${() => save(dupConfirm.action, true)} />` : null}
    ${picker?.supplier ? html`<${PickerSheet} title="Pilih supplier" placeholder="Cari supplier…" items=${supplierOptions.map((s) => ({ ...s, id: s.value }))}
      emptyText="Supplier tidak ditemukan." onClose=${() => setPicker(null)} onPick=${(s) => { set({ supplier_id: String(s.value) }); setPicker(null); }} />` : null}
    ${picker && picker.line !== undefined ? html`<${PickerSheet} title="Pilih bahan baku" placeholder="Cari bahan…"
      items=${[...items].sort((a, b) => (linkOf(b.id) ? 1 : 0) - (linkOf(a.id) ? 1 : 0)).map((i) => ({ ...i, label: i.name, search: i.sku, meta: linkOf(i.id) ? [supplier.name, linkOf(i.id).price ? rupiah(linkOf(i.id).price) + '/' + linkOf(i.id).unit_label : null].filter(Boolean).join(' · ') : 'Satuan ' + i.unit + (i.units.length > 1 ? ' · bisa ' + i.units.filter((u) => !u.is_base).map((u) => u.label).join(', ') : '') }))}
      emptyText="Bahan tidak ditemukan. Minta Admin menambahkannya." onClose=${() => setPicker(null)} onPick=${pickItem} />` : null}
  </div>`;
}
