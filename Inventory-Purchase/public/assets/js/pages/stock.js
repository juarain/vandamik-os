import { html, useState, useApi, api, qty, dateTime, relative, uid, toast, errorFields, normalizeDecimal, dec, rupiah, dateOnly, allOutlets } from '../lib.js';
import { Loading, ErrorBox, StockBadge, SearchBox, Chips, Select, Empty, PageHead, Button, Sheet, Field, DecimalInput, Input, Alert, Pager, Qty, MoveRow } from '../ui.js';

export const MOVEMENT_LABELS = {
  opening: 'Stok awal',
  purchase_in: 'Barang masuk (pembelian)',
  receipt_reversal: 'Batal penerimaan',
  sale_out: 'Terjual (POS)',
  sale_reversal: 'Batal penjualan (POS)',
  adjustment_in: 'Stok opname (+)',
  adjustment_out: 'Stok opname (−)',
};

/** Title of one ledger row; a Reset Stok row says so (it is an adjustment with its own source). */
export function movementTitle(m) {
  if (m.source_type === 'stock_reset') return String(m.qty_change).startsWith('-') ? 'Reset stok (−)' : 'Reset stok (+)';
  // Approved staff stock count from Van Damik Karyawan (inventory_adjustments, reason "count").
  if (m.source_type === 'stock_count') return String(m.qty_change).startsWith('-') ? 'Stok opname karyawan (−)' : 'Stok opname karyawan (+)';
  return MOVEMENT_LABELS[m.type] || m.type;
}

export function StockList({ query }) {
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState(query.status || '');
  const [category, setCategory] = useState('');
  const cats = useApi('categories');
  const { data, error, loading, reload } = useApi('stock', { search, category_id: category, sort: 'name' });

  const rows = data || [];
  const counts = { '': rows.length, safe: 0, low: 0, out: 0 };
  rows.forEach((r) => counts[r.status]++);
  const shown = status ? rows.filter((r) => r.status === status) : rows;
  const activeCats = (cats.data || []).filter((c) => c.status === 'active');

  return html`<div>
    <${PageHead} title="Stok Bahan" />
    <div class="toolbar">
      <div class=${activeCats.length ? 'toolbar-row' : ''}>
        <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari bahan…" />
        ${activeCats.length ? html`<${Select} value=${category} onChange=${setCategory} placeholder="Semua kategori" options=${activeCats.map((c) => ({ value: c.id, label: c.name }))} aria-label="Kategori" />` : null}
      </div>
      <${Chips} value=${status} onChange=${setStatus} options=${[
        { value: '', label: 'Semua', count: counts[''] },
        { value: 'low', label: 'Menipis', count: counts.low },
        { value: 'out', label: 'Habis', count: counts.out },
        { value: 'safe', label: 'Aman', count: counts.safe },
      ]} />
    </div>
    ${loading && !data ? html`<${Loading} rows="6" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : shown.length === 0 ? html`<${Empty} icon="box" title="Tidak ada bahan">${search ? 'Coba kata kunci lain.' : 'Belum ada bahan baku.'}<//>` : html`
    <ul class="list card">
      ${shown.map((s) => html`<li><a class="list-item" href=${'#/stok/' + s.id}>
        <div class="grow">
          <div class="title">${s.name}</div>
          <div class="meta">${s.category_name || 'Tanpa kategori'} · min <${Qty} value=${s.min_stock} unit=${s.unit} /></div>
        </div>
        <div class="right">
          <b class="amount"><${Qty} value=${s.on_hand} unit=${s.unit} /></b>
          <${StockBadge} status=${s.status} />
        </div>
      </a></li>`)}
    </ul>`}
  </div>`;
}

export function StockDetail({ params }) {
  const { data, error, loading, reload } = useApi('stock/' + params.id);
  const [adjust, setAdjust] = useState(false);
  const [page, setPage] = useState(1);
  const history = useApi(data?.can.history ? `stock/${params.id}/movements` : null, { page }, [data?.can.history]);

  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${PageHead} title="Detail Bahan" back="#/stok" /><${ErrorBox} error=${error} onRetry=${reload} />`;
  const s = data;

  return html`<div class="stack-lg">
    <${PageHead} title=${s.name} subtitle=${(s.category_name || 'Tanpa kategori') + (s.sku ? ' · ' + s.sku : '')} back="#/stok" />
    <section class="card card-pad stack">
      <div class="between"><span class="label">Stok sekarang</span><${StockBadge} status=${s.status} /></div>
      <div class="big-number">${qty(s.on_hand)}<small>${s.unit}</small></div>
      <dl class="kv">
        <dt>Batas minimum</dt><dd><${Qty} value=${s.min_stock} unit=${s.unit} /></dd>
        <dt>Diperbarui</dt><dd>${s.updated_at ? dateTime(s.updated_at) : '—'}</dd>
        ${s.last_purchase ? html`<dt>Harga beli terakhir</dt><dd><span class="qty-u">${rupiah(s.last_purchase.price_per_base)}/${s.unit}</span></dd>
          <dt>Pembelian terakhir</dt><dd>${dateOnly(s.last_purchase.date)} · ${s.last_purchase.supplier || '—'}</dd>` : null}
        ${s.purchase_units.length > 1 ? html`<dt>Kemasan beli</dt><dd>${s.purchase_units.filter((u) => !u.is_base).map((u) => `1 ${u.label} = ${qty(u.factor)} ${s.unit}`).join(' · ')}</dd>` : null}
        ${s.item_status !== 'active' ? html`<dt>Status</dt><dd>Nonaktif</dd>` : null}
      </dl>
      ${s.can.adjust && !allOutlets() ? html`<${Button} icon="sliders" onClick=${() => setAdjust(true)}>Sesuaikan stok<//>` : null}
    </section>

    ${s.can.history ? html`<section class="card">
      <div class="card-head"><h3>Riwayat stok</h3></div>
      ${history.loading && !history.data ? html`<div class="card-body"><${Loading} rows="3" /></div>` : history.error ? html`<div class="card-body"><${ErrorBox} error=${history.error} /></div>` :
        history.data.items.length === 0 ? html`<${Empty} icon="clock" title="Belum ada pergerakan" />` : html`
        ${history.data.items.map((m) => html`<${MoveRow} title=${movementTitle(m)} change=${m.qty_change} unit=${s.unit}
          before=${m.balance_before} after=${m.balance_after}
          meta=${[[dateTime(m.at), m.by, m.outlet_name].filter(Boolean).join(' · '), m.source_ref, m.reason].filter(Boolean)} />`)}
        ${history.data.total > history.data.per_page ? html`<div class="card-foot"><${Pager} page=${history.data.page} perPage=${history.data.per_page} total=${history.data.total} onPage=${setPage} /></div>` : null}`}
    </section>` : null}

    ${adjust ? html`<${AdjustSheet} item=${s} onClose=${() => setAdjust(false)} onDone=${() => { setAdjust(false); reload(); history.reload(); }} />` : null}
  </div>`;
}

/**
 * Stock adjustment = a physical count: current stock is shown, the user types the ACTUAL stock,
 * the difference is calculated and shown before saving, and saving records it in the stock history.
 */
export function AdjustSheet({ item, onClose, onDone }) {
  const [actual, setActual] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [key] = useState(uid());
  const fields = errorFields(err);
  const n = normalizeDecimal(actual);
  const diff = n === null ? null : dec.sub(n, item.on_hand);
  const same = diff !== null && dec.cmp(diff, '0') === 0;

  const submit = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api('adjustments', { method: 'POST', body: { item_id: item.id, mode: 'count', qty: n, reason: note.trim() || undefined, idempotency_key: key } });
      toast('Stok ' + item.name + ' disimpan.', 'success');
      onDone();
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };

  return html`<${Sheet} title=${'Sesuaikan stok · ' + item.name} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="primary" loading=${busy} onClick=${submit} disabled=${n === null || same}>Simpan<//>`}>
    <div class="stack">
      <div class="grid-2">
        <div class="card stat"><div class="label">Stok sekarang</div><div class="value"><${Qty} value=${item.on_hand} unit=${item.unit} /></div></div>
        <div class=${'card stat ' + (diff === null || same ? '' : diff.startsWith('-') ? 'bad' : 'good')}><div class="label">Selisih</div>
          <div class="value">${diff === null ? '—' : html`<${Qty} value=${diff} unit=${item.unit} signed />`}</div></div>
      </div>
      <${Field} label="Stok aktual (hasil hitung)" error=${fields.qty}>
        <div class="input-group"><${DecimalInput} value=${actual} onInput=${setActual} invalid=${!!fields.qty} placeholder="0" autofocus aria-label="Stok aktual" /><span class="addon">${item.unit}</span></div>
      <//>
      ${same ? html`<p class="subtle">Sama dengan stok sekarang — tidak ada yang perlu disimpan.</p>` : null}
      <${Field} label="Catatan (opsional)" error=${fields.reason}>
        <${Input} value=${note} onInput=${setNote} maxlength="255" placeholder="Mis. 2 bungkus sobek" />
      <//>
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
  <//>`;
}
