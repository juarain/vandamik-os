// REQUEST ORDER — the plan: what to order, how much, roughly at what price. It never changes stock.
// An open order waits for confirmation ("Menunggu konfirmasi") and is also listed in Pembelian. "Konfirmasi jadi
// pembelian" opens the purchase form filled with this plan; the user corrects it to what was really bought, and
// only that purchase, once the goods are received, changes stock. The square picture for the supplier: ro-image.js.
import { html, useState, useEffect, useMemo, useApi, api, can, rupiah, qty, todayLocal, toast, errorFields, navigate, normalizeDecimal, dec, dateOnly, dateTime, ApiError, outlet } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, LinkButton, Badge, Chips, SearchBox, Empty, Pager, Field, Input, DecimalInput, MoneyInput, Select, Textarea, Alert, PickerSheet, ConfirmSheet, MoreMenu, Qty, outletLabel } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';
import { RoImages } from './ro-image.js';

export const RO_STATUS = { open: ['Menunggu konfirmasi', 'info'], purchased: ['Sudah diproses', 'success'], cancelled: ['Dibatalkan', ''] };

export function RoBadge({ status }) {
  const [label, kind] = RO_STATUS[status] || [status, ''];
  return html`<${Badge} kind=${kind}>${label}<//>`;
}

export function RequestOrderList({ query }) {
  const [status, setStatus] = useState(query.status ?? 'open');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('request-orders', { status, search, page });

  return html`<div>
    <${PageHead} title="Request Order" actions=${html`<${LinkButton} kind="primary" size="sm" icon="plus" href="#/ro/baru">Baru<//>`} />
    <div class="toolbar">
      <${SearchBox} value=${search} onInput=${(v) => { setSearch(v); setPage(1); }} placeholder="Cari nomor, supplier, bahan…" />
      <${Chips} value=${status} onChange=${(v) => { setStatus(v); setPage(1); }} options=${[
        { value: 'open', label: 'Menunggu konfirmasi' }, { value: 'purchased', label: 'Sudah diproses' }, { value: 'cancelled', label: 'Dibatalkan' }, { value: '', label: 'Semua' }]} />
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0
      ? html`<${Empty} icon="clipboard" title=${status === 'open' ? 'Tidak ada rencana pesanan' : 'Tidak ada Request Order'}>Catat bahan yang akan dipesan beserta perkiraan harganya.<//>` : html`
    <ul class="list card">${data.items.map((r) => html`<li><a class="list-item" href=${'#/ro/' + r.id}>
      <div class="grow">
        <div class="title">${r.seller || 'Tanpa supplier'}</div>
        <div class="meta">${r.number} · ${dateOnly(r.order_date)} · ${r.line_count} bahan${!r.is_mine ? ' · ' + r.created_by_name : ''}${outletLabel(r.outlet_name) ? ' · ' + r.outlet_name : ''}</div>
        ${r.items_text ? html`<div class="meta ellipsis">${r.items_text}</div>` : null}
      </div>
      <div class="right"><span class="amount">${rupiah(r.est_total)}</span><${RoBadge} status=${r.status} /></div>
    </a></li>`)}</ul>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

function emptyForm() {
  return { order_date: todayLocal(), supplier_id: '', notes: '', lines: [] };
}

/**
 * The supplier (pabrik) is chosen first. Then only the raw materials of that supplier can be added, and unit
 * and standard price fill in by themselves. The server applies the same rules again when saving.
 */
export function RequestOrderForm({ params, query }) {
  const editing = !!params.id;
  const lookups = useApi('lookups');
  const existing = useApi(editing ? 'request-orders/' + params.id : null);
  const fromLow = !editing && query.dari === 'stok-menipis';
  const low = useApi(fromLow ? 'stock' : null, { sort: 'lowest' });
  // A new plan is kept on this device until it is saved; an edit starts from the server's version.
  const loaded = useState(null);
  const local = useDraft(fromLow ? 'ro-stok-menipis' : 'ro-baru', emptyForm);
  const useLocal = !editing && (!fromLow || !!local[2].restoredAt);
  const [form, setForm] = useLocal ? local : loaded;
  const draft = useLocal ? local[2] : null;
  const [picker, setPicker] = useState(null);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!editing || !existing.data || form) return;
    const r = existing.data;
    setForm({
      order_date: r.order_date, supplier_id: r.supplier_id ? String(r.supplier_id) : '', notes: r.notes || '', version: r.version,
      lines: r.lines.map((l) => ({ item_id: l.item_id, unit_ref: l.unit_ref, qty: l.qty, est_price: l.est_price.split('.')[0], notes: l.notes || '' })),
    });
  }, [existing.data]);
  useEffect(() => { if (fromLow && !form) setForm(emptyForm()); }, []);
  const items = lookups.data?.items || [];
  const itemById = useMemo(() => Object.fromEntries(items.map((i) => [i.id, i])), [items]);
  if (lookups.loading || (editing && existing.loading) || (fromLow && low.loading) || !form) return lookups.error ? html`<${ErrorBox} error=${lookups.error} onRetry=${lookups.reload} />` : html`<${Loading} />`;
  if (existing.error) return html`<${ErrorBox} error=${existing.error} />`;
  if (editing && existing.data && !existing.data.can.edit) return html`<${PageHead} title="Ubah Request Order" back=${'#/ro/' + params.id} /><${Alert} kind="warning">Request Order ini sudah tidak dapat diubah.<//>`;

  const fields = errorFields(err);
  const set = (patch) => setForm((f) => ({ ...f, ...patch }));
  const setLine = (i, patch) => setForm((f) => ({ ...f, lines: f.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)) }));
  const lineError = (i, k) => fields[`lines.${i}.${k}`];
  const calc = (l) => {
    const item = itemById[l.item_id];
    const unit = item?.units.find((u) => u.ref === l.unit_ref);
    const n = normalizeDecimal(l.qty);
    return { item, unit, sub: n !== null && l.est_price !== '' ? dec.mul(n, l.est_price || '0', 2) : null, base: n !== null && unit ? dec.mul(n, unit.factor) : null };
  };
  const total = form.lines.reduce((s, l) => dec.add(s, calc(l).sub || '0'), '0');
  const canPrice = !!lookups.data.can_price;
  const lowIds = new Set((low.data || []).filter((s) => s.status !== 'safe').map((s) => s.id));
  const suppliers = (lookups.data.suppliers || []).map((s) => {
    const n = s.items.filter((x) => lowIds.has(x.item_id) && itemById[x.item_id]).length;
    return { ...s, label: s.name, low: n, disabled: s.items.length === 0, meta: s.items.length === 0 ? 'Belum ada daftar bahan' : s.items.length + ' bahan' + (n ? ' · ' + n + ' menipis' : '') };
  }).sort((a, b) => b.low - a.low);
  const supplier = suppliers.find((s) => String(s.id) === String(form.supplier_id));
  const links = Object.fromEntries((supplier?.items || []).map((x) => [x.item_id, x]));
  /** Standard price of one item in the given unit, or null when the Admin has not set one. */
  const standard = (id, ref, from = links) => {
    const link = from[id];
    const unit = itemById[id]?.units.find((u) => u.ref === ref);
    if (!link?.price || !unit) return null;
    const p = dec.div(dec.mul(link.price, unit.factor), link.unit_factor, 2);
    return p === null ? null : p.replace(/\.00$/, '');
  };
  const newLine = (id, from = links) => {
    const units = itemById[id]?.units || [];
    const ref = units.some((u) => u.ref === from[id]?.unit_ref) ? from[id].unit_ref : (units.find((u) => u.is_base) || units[0])?.ref || '';
    return { item_id: id, unit_ref: ref, qty: '', est_price: standard(id, ref, from) || '', notes: '' };
  };
  const pickSupplier = (s) => {
    setPicker(null);
    if (String(s.id) === String(form.supplier_id)) return;
    const own = Object.fromEntries(s.items.map((x) => [x.item_id, x]));
    const kept = form.lines.filter((l) => own[l.item_id]).map((l) => ({ ...l, est_price: standard(l.item_id, l.unit_ref, own) || l.est_price }));
    const gone = form.lines.length - kept.length;
    // From the low-stock list: what is running out and sold by this supplier is added at once.
    const lowLines = fromLow ? s.items.filter((x) => lowIds.has(x.item_id) && itemById[x.item_id] && !kept.some((l) => l.item_id === x.item_id)).map((x) => newLine(x.item_id, own)) : [];
    setErr(null);
    set({ supplier_id: String(s.id), lines: [...kept, ...lowLines] });
    if (gone) toast(`${gone} bahan dilepas karena tidak dijual ${s.name}.`, 'info');
  };

  const pickItem = (item) => {
    const target = picker.line;
    setPicker(null);
    const dup = form.lines.findIndex((l, j) => l.item_id === item.id && j !== target);
    if (dup >= 0) { toast(item.name + ' sudah ada di baris ' + (dup + 1) + '.', 'error'); return; }
    if (target === 'new') set({ lines: [...form.lines, newLine(item.id)] });
    else setLine(target, { ...newLine(item.id), qty: form.lines[target].qty });
  };

  const save = async () => {
    setBusy(true);
    setErr(null);
    const body = {
      order_date: form.order_date,
      supplier_id: form.supplier_id || null,
      notes: form.notes,
      lines: form.lines.map((l) => ({ item_id: l.item_id, unit_ref: l.unit_ref, qty: normalizeDecimal(l.qty) ?? l.qty, est_price: l.est_price || '0', notes: l.notes })),
      version: form.version,
    };
    try {
      const r = await api(editing ? 'request-orders/' + params.id : 'request-orders', { method: editing ? 'PUT' : 'POST', body });
      draft?.clear();
      toast(`Request Order ${r.number} disimpan. Gambar untuk supplier ada di bawah.`, 'success');
      navigate('/ro/' + r.id);
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };

  return html`<div class="stack-lg">
    <${PageHead} title=${editing ? 'Ubah ' + (existing.data?.number || 'Request Order') : 'Request Order baru'} back=${editing ? '#/ro/' + params.id : '#/ro'} />
    <${DraftNote} draft=${draft} />
    <${Alert} kind="info">Rencana pesanan. <b>Belum menambah stok</b> dan belum dihitung sebagai pembelian.<//>
    ${err && (!(err instanceof ApiError) || err.status !== 422) ? html`<${ErrorBox} error=${err} />` : null}
    ${err instanceof ApiError && err.status === 422 ? html`<${Alert} kind="danger">${fields.lines || 'Periksa kembali isian yang ditandai merah.'}<//>` : null}

    <section class="card card-pad stack">
      <${Field} label="Pesan ke supplier / pabrik" error=${fields.supplier_id}>
        <button type="button" class=${'input between' + (fields.supplier_id ? ' invalid' : '')} style="text-align:left;cursor:pointer" onClick=${() => setPicker({ supplier: true })}>
          <span class=${'ellipsis ' + (supplier ? '' : 'muted')}>${supplier?.name || 'Pilih supplier dulu…'}</span><${Icon} name="chevD" size="18" />
        </button><//>
      ${!suppliers.length ? html`<${Alert} kind="warning">Belum ada supplier. Minta Admin menambahkannya di Data Master, menu Supplier.<//>` : suppliers.every((x) => x.disabled) ? html`<${Alert} kind="warning">Belum ada supplier yang punya daftar bahan. ${can('master.manage') ? html`<a href="#/master/supplier"><b>Atur bahan supplier</b></a>` : 'Minta Admin mengaturnya di Data Master, menu Supplier.'}<//>` : null}
      <${Field} label="Tanggal" error=${fields.order_date}><${Input} type="date" value=${form.order_date} onInput=${(v) => set({ order_date: v })} /><//>
    </section>

    <section class="stack">
      <div class="between"><h2>Bahan yang akan dipesan</h2><span class="subtle">${form.lines.length} bahan</span></div>
      ${form.lines.length === 0 ? html`<div class="card"><${Empty} icon="clipboard" title=${supplier ? 'Belum ada bahan' : 'Pilih supplier dulu'}>${supplier ? 'Tekan "Tambah bahan".' : 'Bahan yang muncul hanya yang dijual supplier itu.'}<//></div>` : null}
      ${form.lines.map((l, i) => {
        const c = calc(l);
        const bad = Object.keys(fields).some((k) => k.startsWith(`lines.${i}.`));
        const std = standard(l.item_id, l.unit_ref);
        return html`<div class=${'line-card stack-sm' + (bad ? ' invalid' : '')} key=${i}>
          <div class="between">
            <button type="button" class="grow" style="background:none;border:0;padding:0;text-align:left;cursor:pointer;min-width:0" onClick=${() => setPicker({ line: i })}>
              <div class="title wrap-anywhere" style="font-weight:700">${c.item?.name || 'Pilih bahan…'}</div>
            </button>
            <${Button} kind="ghost" size="sm" class="btn-icon" icon="trash" aria-label=${'Hapus ' + (c.item?.name || 'baris')} onClick=${() => set({ lines: form.lines.filter((_, j) => j !== i) })} />
          </div>
          ${lineError(i, 'item_id') ? html`<div class="error">${lineError(i, 'item_id')}</div>` : null}
          <div class="grid-2">
            <${Field} label="Jumlah" error=${lineError(i, 'qty')}><${DecimalInput} value=${l.qty} onInput=${(v) => setLine(i, { qty: v })} placeholder="0" invalid=${!!lineError(i, 'qty')} aria-label=${'Jumlah ' + (c.item?.name || '')} /><//>
            <${Field} label="Satuan" error=${lineError(i, 'unit_ref')}><${Select} value=${l.unit_ref} onChange=${(v) => setLine(i, { unit_ref: v, est_price: standard(l.item_id, v) ?? '' })} options=${(c.item?.units || []).map((u) => ({ value: u.ref, label: u.label }))} /><//>
          </div>
          <div class="grid-2" style="align-items:end">
            <${Field} label=${'Harga / ' + (c.unit?.label || 'satuan')} error=${lineError(i, 'est_price')} hint=${std === null ? 'Belum ada harga standar' : canPrice && dec.cmp(l.est_price || '0', std) !== 0 ? 'Standar ' + rupiah(std) : null}>
              ${std !== null && !canPrice ? html`<div class="input readonly">${rupiah(std)}</div>` : html`<${MoneyInput} value=${String(l.est_price).split('.')[0]} onInput=${(v) => setLine(i, { est_price: v })} placeholder="0" />`}<//>
            <div class="right" style="padding-bottom:6px"><div class="amount qty-u">${c.sub !== null ? rupiah(c.sub) : '—'}</div>
              ${c.base && c.unit && !c.unit.is_base ? html`<div class="subtle">= <${Qty} value=${c.base} unit=${c.item.unit} /></div>` : null}</div>
          </div>
        </div>`;
      })}
      <${Button} block icon="plus" onClick=${() => setPicker({ line: 'new' })} disabled=${!supplier || supplier.items.every((x) => form.lines.some((l) => l.item_id === x.item_id))}>Tambah bahan<//>
    </section>

    <section class="card card-pad">
      <${Field} label="Catatan (opsional)"><${Textarea} value=${form.notes} onInput=${(v) => set({ notes: v })} maxlength="1000" placeholder="Mis. pesan lewat WhatsApp, kirim Kamis" /><//>
    </section>

    <div class="sticky-foot">
      <div class="between"><span class="muted">Estimasi total</span><b class="qty-u" style="font-size:19px">${rupiah(total)}</b></div>
      <${Button} kind="primary" icon="check" loading=${busy} disabled=${!form.lines.length} onClick=${save}>Simpan Request Order<//>
    </div>

    ${picker?.supplier ? html`<${PickerSheet} title="Pilih supplier" placeholder="Cari supplier…" items=${suppliers} emptyText="Supplier tidak ditemukan." onClose=${() => setPicker(null)} onPick=${pickSupplier} />` : null}
    ${picker && picker.line !== undefined ? html`<${PickerSheet} title=${'Bahan dari ' + (supplier?.name || 'supplier')} placeholder="Cari bahan…"
      items=${(supplier?.items || []).filter((x) => itemById[x.item_id] && !form.lines.some((l) => l.item_id === x.item_id)).map((x) => ({ ...itemById[x.item_id], label: itemById[x.item_id].name, search: itemById[x.item_id].sku, meta: (x.price ? rupiah(x.price) + ' / ' + x.unit_label : 'Belum ada harga standar') + (lowIds.has(x.item_id) ? ' · stok menipis' : '') }))}
      emptyText="Bahan tidak ditemukan." onClose=${() => setPicker(null)} onPick=${pickItem} />` : null}
  </div>`;
}

export function RequestOrderDetail({ params }) {
  const { data, error, loading, reload } = useApi('request-orders/' + params.id);
  const [cancel, setCancel] = useState(false);
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${PageHead} title="Request Order" back="#/ro" /><${ErrorBox} error=${error} onRetry=${reload} />`;
  const r = data;
  const diff = r.purchase_total !== null ? dec.sub(r.purchase_total, r.est_total) : null;

  return html`<div class="stack-lg">
    <${PageHead} title=${r.seller || 'Request Order'} subtitle=${r.number + ' · ' + dateOnly(r.order_date)} back="#/ro" />

    <section class="card card-pad stack">
      <div class="between"><${RoBadge} status=${r.status} /><div class="right"><span class="subtle">Estimasi</span><div class="amount qty-u" style="font-size:19px">${rupiah(r.est_total)}</div></div></div>
      ${r.status === 'open' ? html`<p class="subtle">Belum menjadi pembelian dan belum menambah stok. Setelah supplier mengonfirmasi, tekan <b>Konfirmasi jadi pembelian</b>. Stok baru bertambah saat barang diterima.</p>` : null}
      ${r.purchase_id ? html`<a class="list-item card" href=${'#/beli/' + r.purchase_id} style="padding:10px 12px">
        <div class="grow"><div class="title">Pembelian ${r.purchase_no}</div><div class="meta">${r.purchase_status_label}</div></div>
        <div class="right"><span class="amount">${rupiah(r.purchase_total)}</span>${diff !== null && dec.cmp(diff, '0') !== 0 ? html`<span class=${'sub-amount ' + (diff.startsWith('-') ? 'plus' : 'minus')}>${diff.startsWith('-') ? '−' : '+'}${rupiah(diff.replace('-', ''))} dari estimasi</span>` : html`<span class="sub-amount">sesuai estimasi</span>`}</div>
        <${Icon} name="chevR" class="chev" /></a>` : r.status === 'purchased' ? html`<p class="subtle">Pembelian terkait sudah dihapus.</p>` : null}
      ${r.status === 'cancelled' && r.cancel_reason ? html`<${Alert} kind="info">Dibatalkan: ${r.cancel_reason}<//>` : null}
      <dl class="kv">
        ${outlet().items.length > 1 ? html`<dt>Cabang</dt><dd>${r.outlet_name}</dd>` : null}
        <dt>Supplier</dt><dd>${r.seller || '-'}</dd>
        <dt>Asal</dt><dd>Request Order ${r.number}</dd>
        <dt>Dibuat oleh</dt><dd>${r.created_by_name}</dd>
        <dt>Waktu</dt><dd>${dateTime(r.created_at)}</dd>
        ${r.closed_by_name ? html`<dt>${r.status === 'cancelled' ? 'Dibatalkan oleh' : 'Diproses oleh'}</dt><dd>${r.closed_by_name}</dd>` : null}
      </dl>
      ${r.notes ? html`<p class="muted" style="white-space:pre-wrap;overflow-wrap:anywhere">${r.notes}</p>` : null}
    </section>

    <section class="card">
      <div class="card-head"><h3>Bahan</h3><span class="subtle">${r.lines.length} bahan</span></div>
      <ul class="list">${r.lines.map((l) => html`<li class="list-item static top">
        <div class="grow"><div class="title">${l.item_name}</div>
          <div class="meta"><${Qty} value=${l.qty} unit=${l.unit_label} /> × <span class="qty-u">${rupiah(l.est_price)}</span>${l.unit_label !== l.base_unit ? html` · = <${Qty} value=${l.qty_base} unit=${l.base_unit} />` : null}</div>
          ${l.notes ? html`<div class="meta wrap-anywhere">Catatan: ${l.notes}</div>` : null}</div>
        <b class="amount">${rupiah(l.subtotal)}</b>
      </li>`)}</ul>
    </section>

    ${r.status !== 'cancelled' ? html`<${RoImages} key=${r.id + ':' + r.version} ro=${r} />` : null}

    ${r.can.purchase || r.can.edit || r.can.cancel ? html`<div class="sticky-foot no-print">
      <div class="btn-row">
        ${r.can.purchase ? html`<${LinkButton} kind="primary" icon="arrowR" href=${'#/beli/baru?ro=' + r.id}>Konfirmasi jadi pembelian<//>` : null}
        <${MoreMenu} iconOnly items=${[
          { label: 'Ubah rencana', icon: 'edit', hidden: !r.can.edit, onClick: () => navigate('/ro/' + r.id + '/ubah') },
          { label: 'Batalkan', icon: 'x', danger: true, hidden: !r.can.cancel, onClick: () => setCancel(true) },
        ]} />
      </div>
    </div>` : null}

    ${cancel ? html`<${ConfirmSheet} title=${'Batalkan ' + r.number + '?'} kind="danger" confirmLabel="Batalkan" reason reasonLabel="Alasan"
      onClose=${() => setCancel(false)} onConfirm=${async (reason) => { await api(`request-orders/${r.id}/cancel`, { method: 'POST', body: { reason: reason || undefined } }); toast('Request Order dibatalkan.', 'success'); reload(); }} />` : null}
  </div>`;
}
