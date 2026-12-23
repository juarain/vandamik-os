import { html, useState, useEffect, useMemo, useApi, api, can, qty, signedQty, rupiah, dateTime, dateOnly, todayLocal, addDays, toast, toastError, download, uid, normalizeDecimal, dec, errorFields, ApiError, outlet, allOutlets } from '../lib.js';
import { Loading, ErrorBox, PageHead, Button, Empty, Pager, Field, Input, Select, Segmented, Alert, Switch, SearchBox, Sheet, DecimalInput, Qty, MoveRow, LinkButton, ChooseOutlet, outletLabel } from '../ui.js';
import { useDraft, DraftNote, Fold } from '../kit.js';
import { movementTitle } from './stock.js';

// ================================================================ stock opname (adjustments)

/**
 * Stock opname for many items at once: current stock → type the actual count → the difference is
 * calculated → save. Every change is recorded in the stock history. "Riwayat" lists past adjustments.
 */
export function StockOpname({ query }) {
  const [tab, setTab] = useState(query.tab === 'riwayat' ? 'history' : query.tab === 'reset' ? 'reset' : 'count');
  return html`<div>
    <${PageHead} title="Stok Opname" />
    <div style="margin-bottom:12px"><${Segmented} value=${tab} onChange=${setTab} options=${[{ value: 'count', label: 'Hitung stok' }, { value: 'reset', label: 'Reset stok' }, { value: 'history', label: 'Riwayat' }]} /></div>
    ${tab === 'count' ? html`<${OpnameCount} onSaved=${() => setTab('history')} />` : tab === 'reset' ? html`<${ResetStock} onSaved=${() => setTab('history')} />` : html`<${AdjustmentHistory} />`}
  </div>`;
}

/**
 * Reset Stok: choose the raw materials (or all), type the REAL physical stock of each (blank = 0),
 * check the before → after list and confirm by typing RESET. Every change becomes a new "Reset stok"
 * row in the stock history (before, after, time, user); nothing in the history is deleted, and the
 * POS uses the new stock at once.
 */
function ResetStock({ onSaved }) {
  const stock = useApi('stock');
  const [search, setSearch] = useState('');
  const [form, setForm, draft] = useDraft('reset-stok', { sel: {}, val: {} });
  const { sel, val } = form;
  const setSel = (next) => setForm((x) => ({ ...x, sel: typeof next === 'function' ? next(x.sel) : next }));
  const setVal = (next) => setForm((x) => ({ ...x, val: typeof next === 'function' ? next(x.val) : next }));
  const [note, setNote] = useState('');
  const [word, setWord] = useState('');
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [key, setKey] = useState(uid());
  if (stock.loading && !stock.data) return html`<${Loading} rows="6" />`;
  if (stock.error) return html`<${ErrorBox} error=${stock.error} onRetry=${stock.reload} />`;

  const items = stock.data;
  const term = search.trim().toLowerCase();
  const shown = items.filter((s) => !term || s.name.toLowerCase().includes(term));
  const chosen = items.filter((s) => sel[s.id]).map((s) => {
    const n = normalizeDecimal(val[s.id] ?? '') ?? (String(val[s.id] ?? '').trim() === '' ? '0' : null);
    return { ...s, actual: n, diff: n === null ? null : dec.sub(n, s.on_hand) };
  });
  const invalid = chosen.filter((c) => c.actual === null || dec.cmp(c.actual, '0') < 0);
  const allShown = shown.length > 0 && shown.every((s) => sel[s.id]);
  const toggleAll = (on) => setSel((cur) => { const n = { ...cur }; shown.forEach((s) => { if (on) n[s.id] = true; else delete n[s.id]; }); return n; });
  const changed = chosen.filter((c) => c.diff !== null && dec.cmp(c.diff, '0') !== 0);

  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const r = await api('adjustments/batch', { method: 'POST', body: { mode: 'reset', confirm: word, idempotency_key: key, note: note.trim() || undefined, lines: chosen.map((c) => ({ item_id: c.id, actual: c.actual })) } });
      toast(`Reset stok selesai: ${r.changed} bahan berubah${r.unchanged ? ', ' + r.unchanged + ' sudah sesuai' : ''}.`, 'success');
      setForm({ sel: {}, val: {} }); draft.clear(); setNote(''); setWord(''); setConfirm(false); setKey(uid()); setBusy(false);
      stock.reload();
      onSaved();
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };

  return html`<div class="stack">
    <${DraftNote} draft=${draft} />
    <${Alert} kind="warning"><b>Reset stok</b> mengatur ulang stok bahan yang dipilih sesuai <b>stok fisik sebenarnya</b>. Kolom yang dikosongkan = 0. Riwayat pembelian, penjualan, dan pergerakan stok sebelumnya <b>tidak dihapus</b>; setiap perubahan tercatat sebagai "Reset stok".<//>
    <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari bahan…" />
    <section class="card">
      <label class="rs-row" style="font-weight:700"><input type="checkbox" checked=${allShown} onChange=${(e) => toggleAll(e.currentTarget.checked)} /><span>Pilih semua${term ? ' (hasil cari)' : ''}</span><span class="subtle" style="text-align:right;font-size:12px">Stok baru</span></label>
      ${shown.length === 0 ? html`<${Empty} icon="search" title="Bahan tidak ditemukan" />` : shown.map((s) => html`<div class=${'rs-row' + (sel[s.id] ? ' on' : '')} key=${s.id}>
        <input type="checkbox" checked=${!!sel[s.id]} aria-label=${'Pilih ' + s.name} onChange=${(e) => { const on = e.currentTarget.checked; setSel((cur) => { const n = { ...cur }; if (on) n[s.id] = true; else delete n[s.id]; return n; }); }} />
        <div><div class="nm">${s.name}</div><div class="sys">Sekarang <${Qty} value=${s.on_hand} unit=${s.unit} /></div></div>
        <div class="input-group"><${DecimalInput} value=${val[s.id] ?? ''} disabled=${!sel[s.id]} onInput=${(v) => setVal((a) => ({ ...a, [s.id]: v }))} placeholder="0" aria-label=${'Stok baru ' + s.name} /><span class="addon">${s.unit}</span></div>
      </div>`)}
    </section>
    <div class="sticky-foot">
      <div class="between"><span class="muted">${chosen.length ? chosen.length + ' bahan dipilih' : 'Belum ada bahan dipilih'}</span>
        ${chosen.length ? html`<button class="btn btn-sm btn-ghost" onClick=${() => { setSel({}); setVal({}); }}>Batal pilih</button>` : null}</div>
      ${invalid.length ? html`<p class="error" style="color:var(--danger);font-weight:700;margin:0">Isi stok baru dengan angka 0 atau lebih: ${invalid.map((c) => c.name).join(', ')}.</p>` : null}
      <${Button} kind="danger" icon="refresh" disabled=${!chosen.length || invalid.length > 0} onClick=${() => { setErr(null); setConfirm(true); }}>Reset stok…<//>
    </div>
    ${confirm ? html`<${Sheet} title="Konfirmasi reset stok" onClose=${busy ? null : () => setConfirm(false)} footer=${html`
        <${Button} onClick=${() => setConfirm(false)} disabled=${busy}>Batal<//>
        <${Button} kind="danger" loading=${busy} disabled=${word.trim().toUpperCase() !== 'RESET'} onClick=${save}>Ya, reset stok<//>`}>
      <div class="stack">
        <p>Stok ${chosen.length} bahan berikut diatur ulang. ${changed.length < chosen.length ? `${chosen.length - changed.length} bahan sudah sama dan tidak berubah.` : ''}</p>
        <section class="card">${chosen.map((c) => html`<${MoveRow} title=${c.name} change=${c.diff} unit=${c.unit} before=${c.on_hand} after=${c.actual} />`)}</section>
        <${Field} label="Catatan (opsional)"><${Input} value=${note} onInput=${setNote} maxlength="255" placeholder="Mis. Hitung ulang stok fisik awal bulan" /><//>
        <${Field} label="Ketik RESET untuk mengonfirmasi" error=${errorFields(err).confirm}><${Input} value=${word} onInput=${setWord} autocomplete="off" placeholder="RESET" /><//>
        <${ErrorBox} error=${err && !errorFields(err).confirm ? err : null} />
      </div>
    <//>` : null}
  </div>`;
}

function OpnameCount({ onSaved }) {
  const stock = useApi('stock');
  const [search, setSearch] = useState('');
  const [actual, setActual, draft] = useDraft('stok-opname', {});
  const [note, setNote] = useState('');
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [key, setKey] = useState(uid());
  if (stock.loading && !stock.data) return html`<${Loading} rows="6" />`;
  if (stock.error) return html`<${ErrorBox} error=${stock.error} onRetry=${stock.reload} />`;

  const items = stock.data;
  const changes = items.map((s) => {
    const n = normalizeDecimal(actual[s.id]);
    return n === null ? null : { ...s, actual: n, diff: dec.sub(n, s.on_hand) };
  }).filter((c) => c && dec.cmp(c.diff, '0') !== 0);
  const term = search.trim().toLowerCase();
  const shown = items.filter((s) => !term || s.name.toLowerCase().includes(term));

  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const r = await api('adjustments/batch', { method: 'POST', body: { idempotency_key: key, note: note.trim() || undefined, lines: changes.map((c) => ({ item_id: c.id, actual: c.actual })) } });
      toast(`Stok opname disimpan: ${r.changed} bahan berubah.`, 'success');
      setActual({});
      draft.clear();
      setNote('');
      setConfirm(false);
      setKey(uid());
      stock.reload();
      onSaved();
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };

  return html`<div class="stack">
    <${DraftNote} draft=${draft} />
    <p class="subtle">Isi kolom <b>Stok aktual</b> hanya untuk bahan yang dihitung. Selisih dihitung otomatis dan tercatat di riwayat stok.</p>
    <${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari bahan…" />
    <section class="card">
      <div class="op-head"><span>Bahan · stok sekarang</span><span>Stok aktual</span><span>Selisih</span></div>
      ${shown.length === 0 ? html`<${Empty} icon="search" title="Bahan tidak ditemukan" />` : shown.map((s) => {
        const n = normalizeDecimal(actual[s.id]);
        const diff = n === null ? null : dec.sub(n, s.on_hand);
        const changed = diff !== null && dec.cmp(diff, '0') !== 0;
        return html`<div class=${'op-row' + (changed ? ' changed' : '')} key=${s.id}>
          <div><div class="nm">${s.name}</div><div class="sys">Sekarang <${Qty} value=${s.on_hand} unit=${s.unit} /></div></div>
          <div class="input-group"><${DecimalInput} value=${actual[s.id] ?? ''} onInput=${(v) => setActual((a) => ({ ...a, [s.id]: v }))} placeholder=${qty(s.on_hand)} aria-label=${'Stok aktual ' + s.name} /><span class="addon">${s.unit}</span></div>
          <div class="df">${changed ? html`<${Qty} value=${diff} unit=${s.unit} signed />` : diff !== null ? html`<span class="subtle">sama</span>` : null}</div>
        </div>`;
      })}
    </section>
    <div class="sticky-foot">
      <div class="between"><span class="muted">${changes.length ? changes.length + ' bahan berubah' : 'Belum ada perubahan'}</span>
        ${changes.length ? html`<button class="btn btn-sm btn-ghost" onClick=${() => setActual({})}>Kosongkan</button>` : null}</div>
      <${Button} kind="primary" icon="check" disabled=${!changes.length} onClick=${() => setConfirm(true)}>Simpan stok opname<//>
    </div>
    ${confirm ? html`<${Sheet} title="Simpan stok opname?" onClose=${busy ? null : () => setConfirm(false)} footer=${html`
        <${Button} onClick=${() => setConfirm(false)} disabled=${busy}>Batal<//>
        <${Button} kind="primary" loading=${busy} onClick=${save}>Ya, simpan<//>`}>
      <div class="stack">
        <section class="card">${changes.map((c) => html`<${MoveRow} title=${c.name} change=${c.diff} unit=${c.unit} before=${c.on_hand} after=${c.actual} />`)}</section>
        <${Field} label="Catatan (opsional)"><${Input} value=${note} onInput=${setNote} maxlength="255" placeholder="Mis. Stok opname akhir bulan" /><//>
        <${ErrorBox} error=${err} />
      </div>
    <//>` : null}
  </div>`;
}

function AdjustmentHistory() {
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('adjustments', { page });
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (data.items.length === 0) return html`<${Empty} icon="sliders" title="Belum ada penyesuaian stok" />`;
  return html`<div>
    <section class="card">${data.items.map((a) => html`<${MoveRow} href=${'#/stok/' + a.item_id} title=${a.item_name + (a.reason_code === 'reset' ? ' · Reset stok' : '')} change=${a.qty_change} unit=${a.unit}
      before=${a.qty_before} after=${a.qty_after}
      meta=${[[dateTime(a.at), a.by, outletLabel(a.outlet_name)].filter(Boolean).join(' · '), a.reason && a.reason !== a.reason_label ? a.reason : null].filter(Boolean)} />`)}</section>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />
  </div>`;
}

// ================================================================ reports

export function Reports() {
  const [tab, setTab] = useState('purchases');
  const today = todayLocal();
  const [from, setFrom] = useState(today.slice(0, 8) + '01');
  const [to, setTo] = useState(today);
  const [group, setGroup] = useState('supplier');
  const [busy, setBusy] = useState(false);
  const quick = (days) => { setFrom(addDays(today, -days + 1)); setTo(today); };

  const exportFile = async () => {
    setBusy(true);
    try { await download('reports/export', { kind: tab === 'movements' ? 'movements' : 'purchases', from, to, group }, 'laporan.xlsx'); } catch (e) { toastError(e); }
    setBusy(false);
  };

  return html`<div class="stack-lg">
    <${PageHead} title="Laporan" actions=${tab !== 'consistency' ? html`<${Button} size="sm" icon="download" loading=${busy} onClick=${exportFile}>Excel<//>` : null} />
    <${Segmented} value=${tab} onChange=${setTab} options=${[{ value: 'purchases', label: 'Pembelian' }, { value: 'movements', label: 'Kartu Stok' }, { value: 'consistency', label: 'Cek Stok' }]} />
    ${tab !== 'consistency' ? html`<section class="card card-pad stack">
      <div class="grid-2">
        <${Field} label="Dari"><${Input} type="date" value=${from} max=${to} onInput=${setFrom} /><//>
        <${Field} label="Sampai"><${Input} type="date" value=${to} max=${today} onInput=${setTo} /><//>
      </div>
      <${Select} value="" aria-label="Pilih cepat" placeholder="Pilih cepat…" options=${[{ value: '1', label: 'Hari ini' }, { value: '7', label: '7 hari terakhir' }, { value: '30', label: '30 hari terakhir' }, { value: 'm', label: 'Bulan ini' }]}
        onChange=${(v) => { if (v === 'm') { setFrom(today.slice(0, 8) + '01'); setTo(today); } else if (v) quick(Number(v)); }} />
      ${tab === 'purchases' ? html`<${Field} label="Kelompokkan per"><${Segmented} value=${group} onChange=${setGroup} options=${[{ value: 'supplier', label: 'Supplier' }, { value: 'item', label: 'Bahan' }, { value: 'day', label: 'Hari' }]} /><//>` : null}
    </section>` : null}
    ${tab === 'purchases' ? html`<${PurchaseReport} from=${from} to=${to} group=${group} />` : tab === 'movements' ? html`<${MovementReport} from=${from} to=${to} />` : html`<${Consistency} />`}
  </div>`;
}

function PurchaseReport({ from, to, group }) {
  const { data, error, loading, reload } = useApi('reports/purchases', { from, to, group });
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const first = group === 'item' ? 'Bahan' : group === 'day' ? 'Tanggal' : 'Supplier/Toko';
  return html`<div class="stack">
    <div class="grid-2">
      <div class="card stat"><div class="label">Total pembelian</div><div class="value">${rupiah(data.total)}</div></div>
      <div class="card stat"><div class="label">Jumlah pembelian</div><div class="value">${data.count}</div></div>
    </div>
    <p class="subtle">Dari pembelian yang disetujui atau diterima.${data.by_status.submitted ? ` ${data.by_status.submitted} pembelian masih menunggu dicek.` : ''}</p>
    <section class="card">${data.rows.length === 0 ? html`<${Empty} icon="chart" title="Tidak ada data pada periode ini" />` : html`
      <table class="table rtable">
        <colgroup><col /><col style="width:30%" /><col style="width:28%" /></colgroup>
        <thead><tr><th>${first}</th><th class="num">${group === 'item' ? 'Jumlah' : 'Transaksi'}</th><th class="num">Total</th></tr></thead>
        <tbody>${data.rows.map((r) => html`<tr>
          <td class="lead">${group === 'day' ? dateOnly(r.label) : r.label}</td>
          ${group === 'item' ? html`<td class="num" data-label="Jumlah"><span><${Qty} value=${r.qty_base} unit=${r.unit} />${r.avg_price_per_base ? html`<div class="subtle">≈ ${rupiah(r.avg_price_per_base)}/${r.unit}</div>` : null}</span></td>`
            : html`<td class="num" data-label="Transaksi">${r.count}</td>`}
          <td class="num" data-label="Total"><b>${rupiah(r.total)}</b></td>
        </tr>`)}</tbody>
      </table>`}
    </section>
  </div>`;
}

function MovementReport({ from, to }) {
  const [itemId, setItemId] = useState('');
  const items = useApi('stock');
  const { data, error, loading, reload } = useApi('reports/movements', { from, to, item_id: itemId });
  return html`<div class="stack">
    <${Field} label="Bahan (untuk rincian)">
      <${Select} value=${itemId} onChange=${setItemId} placeholder="Semua bahan" options=${(items.data || []).map((s) => ({ value: s.id, label: s.name }))} />
    <//>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
    <section class="card"><table class="table rtable">
      <colgroup><col /><col style="width:15%" /><col style="width:15%" /><col style="width:15%" /><col style="width:16%" /></colgroup>
      <thead><tr><th>Bahan</th><th class="num">Awal</th><th class="num">Masuk</th><th class="num">Keluar</th><th class="num">Akhir</th></tr></thead>
      <tbody>${data.rows.map((r) => html`<tr>
        <td class="lead">${r.name}${r.sold !== '0' || r.adjusted !== '0' ? html`<div class="subtle" style="font-weight:500">${r.sold !== '0' ? 'terjual ' + qty(r.sold) + ' ' + r.unit : ''}${r.sold !== '0' && r.adjusted !== '0' ? ' · ' : ''}${r.adjusted !== '0' ? 'opname ' + signedQty(r.adjusted) + ' ' + r.unit : ''}</div>` : null}</td>
        <td class="num" data-label="Awal"><${Qty} value=${r.opening} unit=${r.unit} /></td>
        <td class="num plus" data-label="Masuk"><${Qty} value=${r.in} unit=${r.unit} /></td>
        <td class="num minus" data-label="Keluar"><${Qty} value=${r.out} unit=${r.unit} /></td>
        <td class="num" data-label="Akhir"><b><${Qty} value=${r.closing} unit=${r.unit} /></b></td>
      </tr>`)}</tbody>
    </table></section>
    ${data.detail ? html`<section class="card"><div class="card-head"><h3>Rincian pergerakan</h3></div>
      ${data.detail.length === 0 ? html`<${Empty} icon="clock" title="Tidak ada pergerakan" />` : data.detail.map((m) => html`<${MoveRow} title=${movementTitle(m)}
        change=${m.qty_change} unit=${m.unit} after=${m.balance_after} meta=${[dateTime(m.at) + ' · ' + (m.by || '—'), m.source_ref].filter(Boolean)} />`)}
    </section>` : null}`}
  </div>`;
}

function Consistency() {
  const { data, error, loading, reload } = useApi('reports/consistency');
  if (loading && !data) return html`<${Loading} rows="2" />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<div class="stack">
    ${data.mismatches.length === 0
      ? html`<${Alert} kind="success"><b>Stok cocok.</b> ${data.checked} bahan diperiksa: setiap stok sama dengan jumlah riwayatnya.<//>`
      : html`<${Alert} kind="danger"><b>${data.mismatches.length} bahan tidak cocok.</b> Jangan ubah database secara manual; hubungi developer dengan daftar di bawah.<//>
        <section class="card"><table class="table rtable"><thead><tr><th>Bahan</th><th class="num">Stok</th><th class="num">Jumlah riwayat</th></tr></thead>
        <tbody>${data.mismatches.map((m) => html`<tr><td class="lead">${m.name}</td><td class="num" data-label="Stok">${qty(m.on_hand)}</td><td class="num" data-label="Jumlah riwayat">${qty(m.ledger_sum)}</td></tr>`)}</tbody></table></section>`}
    <div><${Button} size="sm" icon="refresh" onClick=${reload}>Periksa ulang<//></div>
  </div>`;
}

// ================================================================ activity log

const ACTION_LABELS = {
  'purchase.created': 'Pembelian dibuat', 'purchase.updated': 'Pembelian diubah', 'purchase.submitted': 'Pembelian dikirim ke Admin',
  'purchase.approve': 'Pembelian disetujui', 'purchase.return': 'Pembelian dikembalikan', 'purchase.reject': 'Pembelian ditolak',
  'purchase.cancel': 'Pembelian dibatalkan', 'purchase.close': 'Pembelian diselesaikan', 'purchase.received': 'Barang diterima (stok masuk)',
  'purchase.receipt_uploaded': 'Foto nota diunggah', 'receiving.reversed': 'Penerimaan dibatalkan',
  'request_order.created': 'Request Order dibuat', 'request_order.updated': 'Request Order diubah', 'request_order.cancelled': 'Request Order dibatalkan',
  'request_order.purchased': 'Request Order diproses ke pembelian', 'request_order.reopened': 'Request Order dibuka lagi',
  'stock.adjusted': 'Stok disesuaikan', 'stock.reset': 'Reset stok', 'item.created': 'Bahan ditambah', 'item.updated': 'Bahan diubah', 'item.archived': 'Bahan dinonaktifkan',
  'item.restored': 'Bahan diaktifkan', 'item_unit.saved': 'Kemasan bahan disimpan', 'supplier.created': 'Supplier ditambah', 'supplier.updated': 'Supplier diubah', 'supplier.items': 'Bahan & harga supplier diubah',
  'category.created': 'Kategori ditambah', 'category.updated': 'Kategori diubah', 'category.deleted': 'Kategori dihapus', 'category.items': 'Isi kategori diubah',
  'unit.created': 'Satuan ditambah', 'unit.updated': 'Satuan diubah', 'unit.deleted': 'Satuan dihapus',
  'settings.updated': 'Pengaturan diubah', 'report.exported': 'Laporan diunduh', 'data.reset': 'Reset data',
};
const ACTIONS = [
  ['', 'Semua aktivitas'], ['purchase.', 'Pembelian'], ['request_order.', 'Request Order'], ['receiving.', 'Batal penerimaan'], ['stock.', 'Stok opname & reset'],
  ['item', 'Bahan baku'], ['supplier.', 'Supplier'], ['settings.', 'Pengaturan'], ['data.', 'Reset data'], ['report.', 'Unduh laporan'],
];

export function AuditLog() {
  const [action, setAction] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('audit-logs', { action, page });
  return html`<div>
    <${PageHead} title="Log Aktivitas" />
    <div class="toolbar"><${Select} value=${action} onChange=${(v) => { setAction(v); setPage(1); }} options=${ACTIONS.map(([v, l]) => ({ value: v, label: l }))} aria-label="Jenis aktivitas" /></div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0 ? html`<${Empty} icon="shield" title="Belum ada aktivitas" />` : html`
    <ul class="list card">${data.items.map((a) => html`<li class="list-item static top">
      <div class="grow">
        <div class="title">${ACTION_LABELS[a.action] || a.action}${a.target ? html` · <span class="muted">${a.target}</span>` : null}</div>
        <div class="meta">${dateTime(a.at)} · ${a.actor || 'Sistem'}</div>
        ${a.context ? html`<details class="meta"><summary style="cursor:pointer">Detail</summary><div style="font-family:ui-monospace,monospace;font-size:12px;overflow-wrap:anywhere">${JSON.stringify(a.context)}</div></details>` : null}
      </div>
    </li>`)}</ul>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

// ================================================================ settings (Owner)

export function SettingsPage() {
  const { data, error, loading, reload } = useApi('settings');
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState(false);
  const [reset, setReset] = useState(false);
  useEffect(() => { if (data) setF(data); }, [data]);
  if (!f) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="3" />`;
  const dirty = data && ['allow_unregistered_store', 'admin_can_adjust', 'auto_receive_on_submit'].some((k) => data[k] !== f[k]);
  const save = async () => {
    setBusy(true);
    try {
      const r = await api('settings', { method: 'PUT', body: { allow_unregistered_store: f.allow_unregistered_store, admin_can_adjust: f.admin_can_adjust, auto_receive_on_submit: f.auto_receive_on_submit } });
      setF(r);
      reload();
      toast('Pengaturan disimpan.', 'success');
    } catch (e) { toastError(e); }
    setBusy(false);
  };
  return html`<div class="stack-lg">
    <${PageHead} title="Pengaturan" subtitle="Pengguna dan hak akses diatur di Portal." />
    <section class="card card-pad stack">
      <${Switch} label="Boleh beli dari toko tak terdaftar" hint="Staff boleh menulis nama toko sendiri." checked=${f.allow_unregistered_store} onChange=${(v) => setF({ ...f, allow_unregistered_store: v })} />
      <div class="divider" />
      <${Switch} label="Admin boleh stok opname" hint="Jika mati, hanya Owner yang dapat menyesuaikan stok." checked=${f.admin_can_adjust} onChange=${(v) => setF({ ...f, admin_can_adjust: v })} />
      <div class="divider" />
      <${Switch} label="Pembelian Staff langsung masuk stok" hint="Tanpa pemeriksaan Admin. Tidak disarankan." checked=${f.auto_receive_on_submit} onChange=${(v) => setF({ ...f, auto_receive_on_submit: v })} />
      ${f.auto_receive_on_submit ? html`<${Alert} kind="warning">Salah input atau barang yang belum datang langsung menambah stok dan harus dikoreksi lewat Stok Opname.<//>` : null}
      <${Button} kind="primary" loading=${busy} disabled=${!dirty} onClick=${save}>Simpan pengaturan<//>
    </section>

    <section class="card card-pad stack-sm">
      <h3>Data bahan</h3>
      <div class="row-wrap">
        <${LinkButton} icon="tag" href="#/master/kategori">Kategori bahan<//>
        <${LinkButton} icon="scale" href="#/master/satuan">Satuan<//>
      </div>
    </section>

    <${Fold} title="Reset data" hint="Hapus permanen. Jarang dipakai." icon="trash" class="danger-zone"><div class="stack">
      <p class="subtle">Hapus permanen data pembelian, Request Order, atau riwayat stok. Data bahan, supplier, dan pengaturan tidak ikut terhapus. Transaksi penjualan direset di POS → Pengaturan.</p>
      <div><${Button} kind="danger" icon="trash" onClick=${() => { setReset(true); }}>Pilih data yang dihapus…<//></div>
    </div><//>
    ${reset ? html`<${ResetSheet} onClose=${() => setReset(false)} />` : null}
  </div>`;
}

const RESET_OPTIONS = [
  { key: 'request_orders', label: 'Request Order', hint: 'Semua rencana pemesanan. Stok tidak berubah.' },
  { key: 'purchases', label: 'Pembelian & penerimaan barang', hint: 'Semua pembelian, penerimaan, dan foto nota. Stok tidak berubah; Request Order yang sudah diproses kehilangan tautannya.' },
  { key: 'adjustments', label: 'Catatan stok opname', hint: 'Daftar penyesuaian stok. Stok tidak berubah.' },
  { key: 'stock_history', label: 'Riwayat stok', hint: 'Semua pergerakan stok (masuk, terjual, opname) dari Inventory dan POS.' },
  { key: 'audit_logs', label: 'Log aktivitas', hint: 'Catatan siapa melakukan apa. Reset ini sendiri tetap dicatat.' },
];

function ResetSheet({ onClose }) {
  const counts = useApi(allOutlets() ? null : 'settings/reset');
  const [sel, setSel] = useState([]);
  const [stockMode, setStockMode] = useState('keep');
  const [word, setWord] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [done, setDone] = useState(null);
  const all = sel.length === RESET_OPTIONS.length;
  const toggle = (k, on) => setSel(on ? [...new Set([...sel, k])] : sel.filter((x) => x !== k));
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      const r = await api('settings/reset', { method: 'POST', body: { targets: sel, stock_mode: stockMode, confirm: word } });
      setDone(r);
    } catch (e) { setErr(e); }
    setBusy(false);
  };
  if (done) {
    return html`<${Sheet} title="Data sudah dihapus" onClose=${() => location.reload()} footer=${html`<${Button} kind="primary" onClick=${() => location.reload()}>Selesai<//>`}>
      <ul class="list card">${Object.entries(done.deleted).map(([k, n]) => html`<li class="list-item static"><span class="grow">${RESET_OPTIONS.find((o) => o.key === k)?.label || k}</span><b class="num">${n} baris</b></li>`)}</ul>
      ${done.stock_mode ? html`<p class="subtle" style="margin-top:10px">${done.stock_mode === 'zero' ? 'Stok semua bahan sekarang 0.' : 'Stok setiap bahan tetap, dicatat sebagai "Stok awal".'}</p>` : null}
    <//>`;
  }
  if (allOutlets()) return html`<${Sheet} title="Reset Data" onClose=${onClose}><${ChooseOutlet} what="mereset datanya" /><//>`;
  return html`<${Sheet} title="Reset Data" onClose=${busy ? null : onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="danger" icon="trash" loading=${busy} disabled=${!sel.length || word.trim().toUpperCase() !== 'HAPUS'} onClick=${go}>Hapus permanen<//>`}>
    <div class="stack">
      <${Alert} kind="danger">Data yang dipilih${outlet().items.length > 1 ? html` di cabang <b>${outlet().current.name}</b>` : null} <b>dihapus permanen</b> dan tidak dapat dikembalikan. Unduh laporan Excel dulu jika masih dibutuhkan.<//>
      ${counts.loading && !counts.data ? html`<${Loading} rows="3" />` : counts.error ? html`<${ErrorBox} error=${counts.error} />` : html`<div>
        <label class="reset-opt" style="border-bottom:1px solid var(--line)"><input type="checkbox" checked=${all} onChange=${(e) => setSel(e.currentTarget.checked ? RESET_OPTIONS.map((o) => o.key) : [])} /><b>Pilih semua</b><span>Semua data di atas sekaligus.</span></label>
        ${RESET_OPTIONS.map((o) => html`<label class="reset-opt" key=${o.key}>
          <input type="checkbox" checked=${sel.includes(o.key)} onChange=${(e) => toggle(o.key, e.currentTarget.checked)} />
          <b>${o.label} <span class="subtle" style="font-weight:600">· ${counts.data[o.key] ?? 0} data</span></b><span>${o.hint}</span>
        </label>`)}
      </div>`}
      ${sel.includes('stock_history') ? html`<${Field} label="Setelah riwayat stok dihapus, stok bahan:">
        <${Segmented} value=${stockMode} onChange=${setStockMode} options=${[{ value: 'keep', label: 'Tetap seperti sekarang' }, { value: 'zero', label: 'Jadi 0 semua' }]} />
      <//>
      <p class="subtle">${stockMode === 'keep' ? 'Stok sekarang dicatat ulang sebagai "Stok awal".' : `Stok ${counts.data?.items_with_stock ?? 0} bahan menjadi 0 — lakukan stok opname sebelum berjualan.`} Transaksi POS lama yang di-void setelah ini tidak mengembalikan stok.</p>` : null}
      ${all ? html`<${Alert} kind="danger"><b>Reset seluruh data Inventory.</b> Semua pembelian, Request Order, catatan stok opname, riwayat stok, dan log aktivitas Inventory akan hilang.<//>` : null}
      ${sel.length ? html`<${Field} label="Ketik HAPUS untuk mengonfirmasi" error=${errorFields(err).confirm}>
        <${Input} value=${word} onInput=${setWord} autocomplete="off" placeholder="HAPUS" />
      <//>` : null}
      <${ErrorBox} error=${err && !errorFields(err).confirm ? err : null} />
    </div>
  <//>`;
}
