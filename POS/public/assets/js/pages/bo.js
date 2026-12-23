// Backoffice: dashboard, transactions, manual input, shifts, reports, stock, payment methods, settings, reset, activity log.
import { html, useState, useEffect, useMemo, useRef, useReducer, useApi, api, can, session, rupiah, qty, dateTime, dateOnly, timeOnly, todayLocal, addDays, toast, toastError, download, ApiError, errorFields, outlet, allOutlets, outletTz } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, LinkButton, Badge, SearchBox, Select, Empty, Pager, Sheet, Field, Input, Textarea, Alert, Switch, Segmented, ConfirmSheet, Chips, StockBadge, SubNav, Qty, MoveRow, Toggle, MoveButtons, ChooseOutlet, outletLabel } from '../ui.js';
import { useDraft, DraftNote, Fold } from '../kit.js';
import { cartReducer, indexMenu, cartTotals, ProductSheet, CartLines, ShortageBox, DiscountSheet, PaymentSheet, ORDER_TYPES, methodName, useCartGuard, soldOutInfo } from '../order.js';
import { printReceipt, receiptPreviewDoc, paperContentMm } from '../print.js';

const STATUS_KIND = { paid: 'success', pending_payment: 'warning', expired: 'danger', cancelled: '', voided: 'danger' };
const MOVEMENT = { opening: 'Stok awal', purchase_in: 'Pembelian', receipt_reversal: 'Batal penerimaan', sale_out: 'Terjual', sale_reversal: 'Void penjualan', adjustment_in: 'Stok opname (+)', adjustment_out: 'Stok opname (−)' };
const movementTitle = (m) => (m.source_type === 'stock_reset' ? (String(m.qty_change).startsWith('-') ? 'Reset stok (−)' : 'Reset stok (+)') : MOVEMENT[m.type] || m.type);
const ENTRY_TYPE_LABEL = { cash_in: 'Pemasukan', expense: 'Pengeluaran', deposit: 'Setoran tunai' };

// ================================================================ dashboard

export function Dashboard() {
  const { data, error, loading, reload } = useApi(can('reports.view') ? 'admin/dashboard' : null);
  const [top, setTop] = useState('product');
  if (!can('reports.view')) return html`<${PageHead} title="Backoffice" /><${Alert} kind="info">Pilih menu di samping.<//>`;
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const d = data;
  const tops = { product: ['Produk', d.top_products], variant: ['Variasi', d.top_variants], addon: ['Add-on', d.top_addons] };
  const topList = tops[top][1];
  return html`<div class="stack-lg">
    <${PageHead} title="Dashboard" subtitle=${'Hari ini, ' + dateOnly(d.date)} actions=${html`<${Button} size="sm" kind="ghost" icon="refresh" aria-label="Muat ulang" onClick=${reload} />`} />
    <div class="grid-2">
      <div class="card stat"><div class="label">Penjualan</div><div class="value">${rupiah(d.sales)}</div></div>
      <div class="card stat"><div class="label">Transaksi</div><div class="value">${d.transactions}</div></div>
    </div>
    ${d.by_method.length || d.by_order_type.length ? html`<${Fold} title="Rincian hari ini" hint="Per metode bayar dan jenis pesanan"><dl class="kv">
        ${d.by_method.map((m) => html`<dt>${m.name} <span class="subtle">(${m.count})</span></dt><dd>${rupiah(m.total)}</dd>`)}
        ${d.by_order_type.length ? html`<dt style="grid-column:1/-1;margin-top:6px" class="section-title">Jenis pesanan</dt>` : null}
        ${d.by_order_type.map((o) => html`<dt>${o.label}</dt><dd>${o.count} transaksi</dd>`)}
      </dl><//>` : null}
    ${d.cash_entries && (Number(d.cash_entries.income) || Number(d.cash_entries.expense) || Number(d.cash_entries.deposit)) ? html`<section class="card">
      <div class="card-head"><h3>Kas masuk/keluar hari ini</h3>${can('reports.view') ? html`<a class="subtle" href="#/bo/laporan?tab=kas">Rincian</a>` : null}</div>
      <div class="card-body"><dl class="kv"><dt>Pemasukan tunai</dt><dd class="plus">+${rupiah(d.cash_entries.income)}</dd><dt>Pengeluaran tunai</dt><dd class="minus">−${rupiah(d.cash_entries.expense)}</dd><dt>Setoran tunai</dt><dd>−${rupiah(d.cash_entries.deposit)}</dd></dl></div>
    </section>` : null}
    ${d.pending_qris ? html`<${Alert} kind="warning">${d.pending_qris} transaksi QRIS menunggu konfirmasi kasir.<//>` : null}
    ${d.open_shifts.length ? html`<p class="subtle">Shift terbuka: ${d.open_shifts.map((s) => [s.cashier, outletLabel(s.outlet_name)].filter(Boolean).join(', ') + ' (sejak ' + timeOnly(s.opened_at) + ')').join(', ')}</p>` : null}
    <div class="grid-2 collapse" style="align-items:start">
      <section class="card">
        <div class="card-head"><h3>Terlaris hari ini</h3></div>
        <div class="card-body" style="padding-bottom:4px"><${Segmented} label="Jenis" value=${top} onChange=${setTop} options=${Object.entries(tops).map(([value, t]) => ({ value, label: t[0] }))} /></div>
        ${topList.length === 0 ? html`<div class="card-body subtle">Belum ada data hari ini.</div>` : html`<ul class="list">${topList.map((r, i) => html`<li class="list-item static" style="min-height:42px"><span class="subtle" style="flex:none">${i + 1}.</span><span class="grow wrap-anywhere">${r.name}</span><b class="amount">${r.qty}×</b></li>`)}</ul>`}
      </section>
      <section class="card">
        <div class="card-head"><h3>Stok menipis</h3><a class="subtle" href="#/bo/stok">Semua</a></div>
        ${d.low_stock.length === 0 ? html`<div class="card-body subtle">Semua bahan aman.</div>` : html`<ul class="list">${d.low_stock.map((s) => html`<li class="list-item static" style="min-height:42px"><span class="grow wrap-anywhere">${s.name}</span><div class="right"><span class="amount"><${Qty} value=${s.on_hand} unit=${s.unit} /></span><${StockBadge} status=${s.status} /></div></li>`)}</ul>`}
      </section>
    </div>
    <section class="card">
      <div class="card-head"><h3>Transaksi terbaru</h3><a class="subtle" href="#/bo/transaksi">Semua</a></div>
      ${d.recent.length === 0 ? html`<div class="card-body subtle">Belum ada transaksi.</div>` : html`<ul class="list">${d.recent.map((t) => html`<li><a class="list-item" href=${'#/bo/transaksi?id=' + t.id}>
        <div class="grow"><div class="title">${t.number}</div><div class="meta">${dateTime(t.created_at)} · ${t.cashier_name}</div></div>
        <div class="right"><span class="amount">${rupiah(t.total)}</span><${Badge} kind=${STATUS_KIND[t.status]}>${t.status_label}<//></div></a></li>`)}</ul>`}
    </section>
  </div>`;
}

// ================================================================ transactions

export function Transactions({ query }) {
  const today = todayLocal();
  const [from, setFrom] = useState(today);
  const [to, setTo] = useState(today);
  const [status, setStatus] = useState('');
  const [method, setMethod] = useState('');
  const [type, setType] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [more, setMore] = useState(false);
  const [open, setOpen] = useState(query.id ? Number(query.id) : null);
  const { data, error, loading, reload } = useApi('transactions', { from, to, status, method, order_type: type, search, page });
  const methods = session.me.payment_methods || [];
  const reset = (fn) => (v) => { fn(v); setPage(1); };
  return html`<div>
    <${PageHead} title="Transaksi" actions=${can('transactions.manual') ? html`<${LinkButton} size="sm" icon="plus" href="#/bo/manual">Input manual<//>` : null} />
    <div class="toolbar">
      <div class="grid-2"><${Field} label="Dari"><${Input} type="date" value=${from} max=${to} onInput=${reset(setFrom)} /><//><${Field} label="Sampai"><${Input} type="date" value=${to} max=${today} onInput=${reset(setTo)} /><//></div>
      <${SearchBox} value=${search} onInput=${reset(setSearch)} placeholder="Cari nomor atau produk…" />
      <${Chips} value=${status} onChange=${reset(setStatus)} options=${[{ value: '', label: 'Semua' }, { value: 'paid', label: 'Lunas' }, { value: 'pending_payment,expired', label: 'Menunggu' }, { value: 'voided', label: 'Void' }, { value: 'cancelled', label: 'Batal' }]} />
      ${more ? html`<div class="toolbar-row">
        <${Select} value=${method} onChange=${reset(setMethod)} placeholder="Semua metode" options=${methods.map((m) => ({ value: m.code, label: m.name }))} aria-label="Metode bayar" />
        <${Select} value=${type} onChange=${reset(setType)} placeholder="Semua jenis pesanan" options=${ORDER_TYPES} aria-label="Jenis pesanan" />
      </div>` : html`<div><button class="btn btn-sm btn-ghost" onClick=${() => setMore(true)}><${Icon} name="sliders" />Filter metode & jenis pesanan</button></div>`}
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
      <p class="subtle" style="margin-bottom:8px">${data.total} transaksi · lunas <b>${rupiah(data.sum)}</b></p>
      ${data.items.length === 0 ? html`<${Empty} icon="receipt" title="Tidak ada transaksi" />` : html`<ul class="list card">${data.items.map((t) => html`<li><button class="list-item" onClick=${() => setOpen(t.id)}>
        <div class="grow"><div class="title">${t.number}${t.channel === 'manual' ? html` <${Badge} plain>Manual<//>` : null}</div>
          <div class="meta">${[dateTime(t.created_at), t.cashier_name, outletLabel(t.outlet_name)].filter(Boolean).join(' · ')}</div>
          <div class="meta">${[t.order_type_label, methodName(t.payment_method, t)].filter(Boolean).join(' · ')}</div>
          <div class="meta ellipsis">${t.items_text}</div></div>
        <div class="right"><span class="amount">${rupiah(t.total)}</span><${Badge} kind=${STATUS_KIND[t.status]}>${t.status_label}<//></div>
      </button></li>`)}</ul>`}
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
    ${open ? html`<${TransactionSheet} id=${open} onClose=${() => setOpen(null)} onChanged=${reload} />` : null}
  </div>`;
}

export function TransactionSheet({ id, onClose, onChanged }) {
  const { data: t, error, loading, reload } = useApi('transactions/' + id);
  const [voiding, setVoiding] = useState(false);
  const reprint = async () => {
    try { await printReceipt(t); await api(`transactions/${t.id}/printed`, { method: 'POST' }); reload(); } catch (e) { toastError(e); }
  };
  return html`<${Sheet} title=${t ? t.number : 'Transaksi'} wide onClose=${onClose} footer=${t && (t.can.print || t.can.void) ? html`
      ${t.can.print ? html`<${Button} icon="printer" onClick=${reprint}>${t.print_count ? 'Cetak ulang' : 'Cetak'}<//>` : null}
      ${t.can.void ? html`<${Button} kind="danger" icon="undo" onClick=${() => setVoiding(true)}>Void<//>` : null}` : null}>
    ${loading && !t ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} />` : html`<div class="stack">
      <div class="between"><${Badge} kind=${STATUS_KIND[t.status]}>${t.status_label}<//><b class="qty-u" style="font-size:21px">${rupiah(t.total)}</b></div>
      ${t.status === 'voided' ? html`<${Alert} kind="danger"><b>Void</b> oleh ${t.voided_by_name}, ${dateTime(t.voided_at)}: ${t.void_reason}. Stok sudah dikembalikan.<//>` : null}
      ${t.status === 'cancelled' ? html`<${Alert} kind="info">Dibatalkan oleh ${t.cancelled_by_name}${t.cancel_reason ? ': ' + t.cancel_reason : ''}<//>` : null}
      <dl class="kv">
        <dt>${t.channel === 'manual' ? 'Tanggal transaksi' : 'Waktu'}</dt><dd>${dateTime(t.created_at)}</dd>
        ${t.paid_at && t.paid_at !== t.created_at ? html`<dt>Lunas</dt><dd>${dateTime(t.paid_at)}${t.payment_method === 'qris' && t.confirmed_by_name ? ' · dikonfirmasi ' + t.confirmed_by_name : ''}</dd>` : null}
        ${t.channel === 'manual' && t.entered_at ? html`<dt>Diinput</dt><dd>${dateTime(t.entered_at)}</dd>` : null}
        ${outlet().items.length > 1 ? html`<dt>Cabang</dt><dd>${t.outlet_name}</dd>` : null}
        ${t.business_date ? html`<dt>Hari kerja</dt><dd>${dateOnly(t.business_date)}</dd>` : null}
        <dt>Kasir</dt><dd>${t.cashier_name}${t.channel === 'manual' ? ' (manual)' : ''}</dd>
        ${t.order_type_label ? html`<dt>Jenis pesanan</dt><dd>${t.order_type_label}</dd>` : null}
        ${t.customer_name ? html`<dt>Pelanggan</dt><dd>${t.customer_name}${t.customer_phone ? ' · ' + t.customer_phone : ''}</dd>` : null}
        <dt>Metode</dt><dd>${methodName(t.payment_method, t)}</dd>
        ${t.payment_method === 'cash' && t.amount_tendered ? html`<dt>Diterima / kembali</dt><dd>${rupiah(t.amount_tendered)} / ${rupiah(t.change_amount)}</dd>` : null}
        <dt>Dicetak</dt><dd>${t.print_count}×</dd>
      </dl>
      ${t.order_note ? html`<p class="muted wrap-anywhere">Catatan: ${t.order_note}</p>` : null}
      <section class="card"><ul class="list">${t.items.map((i) => html`<li class="list-item static top">
        <div class="grow"><div class="title">${i.qty}× ${i.product_name}${i.variant_name ? ' — ' + i.variant_name : ''}</div>
          ${i.addons.length ? html`<div class="meta">+ ${i.addons.map((a) => a.name + (a.qty > 1 ? ' ×' + a.qty : '') + (Number(a.unit_price) ? ' (' + rupiah(a.unit_price) + ')' : '')).join(', ')}</div>` : null}
          ${i.note ? html`<div class="meta">Catatan: ${i.note}</div>` : null}
          <div class="meta">@ <span class="qty-u">${rupiah(Number(i.unit_price) + Number(i.addons_per_unit))}</span></div></div>
        <b class="amount">${rupiah(i.line_total)}</b></li>`)}</ul>
        <div class="card-foot"><dl class="kv"><dt>Subtotal</dt><dd>${rupiah(t.subtotal)}</dd>${Number(t.discount_amount) ? html`<dt>Diskon</dt><dd>−${rupiah(t.discount_amount)}</dd>` : null}<dt><b>Total</b></dt><dd>${rupiah(t.total)}</dd></dl></div>
      </section>
      ${t.stock_lines.length ? html`<details class="card"><summary class="card-head" style="cursor:pointer;border-bottom:0"><h3>Bahan yang dipakai</h3><${Icon} name="chevD" size="18" /></summary>
        <ul class="list" style="border-top:1px solid var(--line)">${t.stock_lines.map((s) => html`<li class="list-item static" style="min-height:40px"><span class="grow wrap-anywhere">${s.name}</span>
          <span class="right"><${Qty} value=${s.qty} unit=${s.unit} />${s.reversed ? html`<${Badge} plain>dikembalikan<//>` : s.deducted ? null : html`<${Badge} plain kind="warning">belum dipotong<//>`}</span></li>`)}</ul>
      </details>` : null}
    </div>`}
    ${voiding ? html`<${ConfirmSheet} title=${'Void ' + t.number + '?'} kind="danger" confirmLabel="Void transaksi" reason reasonLabel="Alasan" reasonRequired
      message="Transaksi tetap tersimpan dengan status Void dan stok bahan dikembalikan." onClose=${() => setVoiding(false)}
      onConfirm=${async (reason) => { await api(`transactions/${t.id}/void`, { method: 'POST', body: { reason } }); toast('Transaksi di-void. Stok dikembalikan.', 'success'); reload(); onChanged?.(); }} />` : null}
  <//>`;
}

// ================================================================ manual transaction (Owner/Admin)

const nowTime = () => new Date().toLocaleTimeString('en-GB', { timeZone: outletTz(), hour: '2-digit', minute: '2-digit' });

/**
 * Sales that did not go through the cashier screen. The TRANSACTION DATE is required (pre-filled with
 * today, can be changed): reports and recaps use it, so a sale of an earlier day never counts as today.
 * A manual sale is never part of a cashier's shift (it did not go into the drawer).
 */
export function ManualTransaction() {
  if (allOutlets()) return html`<div class="stack-lg"><${PageHead} title="Input Transaksi Manual" back="#/bo/transaksi" /><${ChooseOutlet} what="mencatat transaksi" /></div>`;
  return html`<${ManualForm} />`;
}

function ManualForm() {
  const today = todayLocal();
  const [menuRaw, setMenuRaw] = useState(null);
  const [err, setErr] = useState(null);
  const [f, setF, draft] = useDraft('transaksi-manual', () => ({ cart: [], date: today, time: nowTime(), orderType: 'online', customer: '', phone: '', note: '', discount: null }));
  const [cart, dispatch] = useReducer(cartReducer, f.cart);
  const { date, time, orderType, customer, phone, note, discount } = f;
  const put = (k) => (v) => setF((x) => ({ ...x, [k]: v }));
  const [setDate, setTime, setOrderType, setCustomer, setPhone, setNote, setDiscount] = ['date', 'time', 'orderType', 'customer', 'phone', 'note', 'discount'].map(put);
  useEffect(() => { if (cart !== f.cart) setF((x) => ({ ...x, cart })); }, [cart]);
  const [sheet, setSheet] = useState(null);
  const [stockErr, setStockErr] = useState(null);
  const [done, setDone] = useState(null);
  const [q, setQ] = useState('');
  const loadMenu = () => api('menu').then((m) => { setMenuRaw(m); setErr(null); }).catch(setErr);
  useEffect(() => { loadMenu(); }, []);
  useEffect(() => setStockErr(null), [cart]);
  const menu = useMemo(() => (menuRaw ? indexMenu(menuRaw) : null), [menuRaw]);
  const guard = useCartGuard(cart, dispatch, menu);
  if (err && !menu) return html`<${ErrorBox} error=${err} onRetry=${loadMenu} />`;
  if (!menu) return html`<div class="stack-lg"><${PageHead} title="Input Transaksi Manual" back="#/bo/transaksi" /><${Loading} rows="5" /></div>`;
  const totals = cartTotals(cart, menu, discount);
  const minDate = addDays(today, -366);
  const dateOk = /^\d{4}-\d{2}-\d{2}$/.test(date) && date <= today && date >= minDate;
  const timeOk = !time || (/^\d{2}:\d{2}$/.test(time) && !(date === today && time > nowTime()));
  const past = dateOk && date < today;
  const order = {
    items: cart.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, qty: l.qty, note: l.note || undefined, addons: l.addons })),
    discount: discount || undefined, order_type: orderType, note: note || undefined, customer_name: customer || undefined, customer_phone: phone || undefined,
    transaction_date: date, transaction_time: time || undefined,
  };
  const products = menu.products.filter((p) => !q || p.name.toLowerCase().includes(q.toLowerCase()));
  const dateErr = stockErr?.fields?.transaction_date || stockErr?.fields?.transaction_time;
  const pick = (p) => {
    if (!p.available) {
      if (p.sold_out_reason === 'manual') toast(p.name + ' sedang ditandai Habis (Produk → Tersedia dijual).', 'error');
      else guard.explain(soldOutInfo(p, menu));
      return;
    }
    if (p.requires_choice) setSheet({ kind: 'product', product: p });
    else guard.tryDispatch({ type: 'add', line: { product_id: p.id, variant_id: null, qty: 1, addons: [], note: '' } });
  };

  if (done) {
    return html`<div class="stack-lg">
      <${PageHead} title="Transaksi tersimpan" back="#/bo/transaksi" />
      <${Alert} kind="success"><b>${done.number}</b> · ${rupiah(done.total)} · ${done.status_label}<br />Tanggal transaksi: <b>${dateTime(done.created_at)}</b><//>
      <div class="btn-row"><${Button} icon="printer" onClick=${() => printReceipt(done).then(() => api(`transactions/${done.id}/printed`, { method: 'POST' })).catch(toastError)}>Cetak struk<//>
        <${Button} kind="primary" onClick=${() => { setDone(null); loadMenu(); }}>Input transaksi lain<//></div>
    </div>`;
  }

  return html`<div class="stack-lg">
    <${PageHead} title="Input Transaksi Manual" subtitle="Untuk pesanan yang tidak lewat layar kasir. Stok dipotong sama seperti kasir; tidak masuk kas shift." back="#/bo/transaksi" />
    <${DraftNote} draft=${draft} onReset=${() => dispatch({ type: 'clear' })} />
    <section class="card card-pad stack">
      <h3>1. Tanggal transaksi</h3>
      <div class="grid-2">
        <${Field} label="Tanggal (wajib)" error=${!dateOk ? 'Isi tanggal antara ' + dateOnly(minDate) + ' dan hari ini.' : stockErr?.fields?.transaction_date}>
          <${Input} type="date" value=${date} min=${minDate} max=${today} required onInput=${(v) => { setDate(v); setStockErr(null); }} invalid=${!dateOk} /><//>
        <${Field} label="Jam (opsional)" error=${!timeOk ? 'Jam belum terjadi.' : stockErr?.fields?.transaction_time}>
          <${Input} type="time" value=${time} onInput=${(v) => { setTime(v); setStockErr(null); }} invalid=${!timeOk} /><//>
      </div>
      ${past ? html`<${Alert} kind="info">Tercatat sebagai penjualan <b>${dateOnly(date)}</b> di laporan dan rekap — bukan penjualan hari ini.<//>` : null}
    </section>
    <section class="card card-pad stack">
      <h3>2. Pilih produk</h3>
      <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari produk…" />
      <ul class="list card" style="max-height:320px;overflow-y:auto">${products.map((p) => html`<li><button class="list-item" onClick=${() => pick(p)} aria-disabled=${!p.available}>
        <div class="grow"><div class="title">${p.name}</div><div class="meta">${p.price_is_from ? 'mulai ' : ''}${rupiah(p.price)}${p.available ? '' : p.sold_out_reason === 'manual' ? ' · Ditandai habis' : ' · Habis (kurang: ' + (p.short || []).map((s) => s.name).join(', ') + ')'}</div></div><${Icon} name=${p.available ? 'plus' : 'info'} /></button></li>`)}</ul>
    </section>
    <section class="card card-pad stack">
      <h3>3. Keranjang</h3>
      <${ShortageBox} error=${stockErr && stockErr.code === 'insufficient_stock' ? stockErr : null} />
      ${stockErr && stockErr.code !== 'insufficient_stock' && !dateErr ? html`<${Alert} kind="danger">${Object.values(stockErr.fields || {})[0] || stockErr.message}<//>` : null}
      <${CartLines} cart=${cart} dispatch=${guard.tryDispatch} menu=${menu} onEdit=${(l) => setSheet({ kind: 'product', product: menu.productById[l.product_id], edit: l })} />
    </section>
    <section class="card card-pad stack">
      <h3>4. Jenis pesanan</h3>
      <${Segmented} value=${orderType} onChange=${setOrderType} options=${ORDER_TYPES} />
      <details>
        <summary class="btn btn-sm btn-ghost" style="width:auto"><${Icon} name="plus" />Nama pelanggan / catatan (opsional)</summary>
        <div class="stack" style="margin-top:10px">
          <div class="grid-2 collapse"><${Field} label="Nama pelanggan"><${Input} value=${customer} onInput=${setCustomer} maxlength="120" /><//><${Field} label="No. HP / WhatsApp"><${Input} type="tel" inputmode="tel" value=${phone} onInput=${setPhone} maxlength="30" /><//></div>
          <${Field} label="Catatan pesanan"><${Textarea} value=${note} onInput=${setNote} maxlength="500" /><//>
        </div>
      </details>
    </section>
    <div class="sticky-foot">
      <div class="between"><span class="muted">${dateOk ? dateOnly(date) : 'Tanggal belum valid'} · Subtotal ${rupiah(totals.subtotal)}${totals.discount ? ' · diskon −' + rupiah(totals.discount) : ''}</span><b class="qty-u" style="font-size:19px">${rupiah(totals.total)}</b></div>
      <div class="btn-row">
        ${can('discount.apply') ? html`<${Button} icon="tag" disabled=${!cart.length} onClick=${() => setSheet({ kind: 'discount' })}>Diskon<//>` : null}
        <${Button} kind="primary" icon="wallet" disabled=${!cart.length || !dateOk || !timeOk} onClick=${() => setSheet({ kind: 'pay' })}>Bayar & simpan<//>
      </div>
    </div>
    ${sheet?.kind === 'product' ? html`<${ProductSheet} product=${sheet.product} menu=${menu} cart=${cart} initial=${sheet.edit} onClose=${() => setSheet(null)} onAdd=${(line) => { if (guard.tryDispatch(sheet.edit ? { type: 'replace', key: sheet.edit.key, line } : { type: 'add', line })) setSheet(null); }} />` : null}
    ${sheet?.kind === 'discount' ? html`<${DiscountSheet} discount=${discount} subtotal=${totals.subtotal} onClose=${() => setSheet(null)} onDone=${(d) => { setDiscount(d.type === 'none' ? null : d); setSheet(null); }} />` : null}
    ${sheet?.kind === 'pay' ? html`<${PaymentSheet} order=${order} totals=${totals} channel="manual" allowQrisPaid qrisPaidLocked=${past} onClose=${() => setSheet(null)}
      onPaid=${(t) => { setSheet(null); setDone(t); dispatch({ type: 'clear' }); setF({ cart: [], date: today, time: nowTime(), orderType, customer: '', phone: '', note: '', discount: null }); draft.clear(); }} onStockError=${(e) => { setSheet(null); setStockErr(e); loadMenu(); window.scrollTo({ top: 0, behavior: 'smooth' }); }} />` : null}
    ${guard.sheet}
  </div>`;
}

// ================================================================ shifts

export function Shifts() {
  const [page, setPage] = useState(1);
  const [open, setOpen] = useState(null);
  const { data, error, loading, reload } = useApi('shifts', { page });
  return html`<div>
    <${PageHead} title="Shift Kasir" />
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0 ? html`<${Empty} icon="clock" title="Belum ada shift" />` : html`
    <ul class="list card">${data.items.map((s) => html`<li><button class="list-item" onClick=${() => setOpen(s.id)}>
      <div class="grow"><div class="title">${s.cashier_name}${outletLabel(s.outlet_name) ? ' · ' + s.outlet_name : ''}</div><div class="meta">${s.number} · ${dateTime(s.opened_at)}${s.closed_at ? ' – ' + timeOnly(s.closed_at) : ''} · ${s.transactions} transaksi</div></div>
      <div class="right">${s.status === 'open' ? html`<${Badge} kind="success">Terbuka<//>` : html`<span class=${'amount ' + (Number(s.difference) === 0 ? 'plus' : 'minus')}>${Number(s.difference) > 0 ? '+' : ''}${rupiah(s.difference)}</span><span class="sub-amount">selisih kas</span>`}</div>
    </button></li>`)}</ul>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
    ${open ? html`<${ShiftSheet} id=${open} onClose=${() => setOpen(null)} />` : null}
  </div>`;
}

function ShiftSheet({ id, onClose }) {
  const { data: s, error, loading } = useApi('shifts/' + id);
  return html`<${Sheet} title=${s ? 'Shift ' + s.number : 'Shift'} onClose=${onClose}>
    ${loading && !s ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} />` : html`<div class="stack">
      <dl class="kv">
        <dt>Kasir</dt><dd>${s.cashier_name}</dd>${outlet().items.length > 1 ? html`<dt>Cabang</dt><dd>${s.outlet_name}</dd>` : null}${s.business_date ? html`<dt>Hari kerja</dt><dd>${dateOnly(s.business_date)}</dd>` : null}<dt>Dibuka</dt><dd>${dateTime(s.opened_at)}</dd>${s.closed_at ? html`<dt>Ditutup</dt><dd>${dateTime(s.closed_at)}${s.closed_by_name && s.closed_by_name !== s.cashier_name ? ' oleh ' + s.closed_by_name : ''}</dd>` : null}
        <dt>Transaksi</dt><dd>${s.transactions}</dd>
      </dl>
      <section class="card card-pad"><div class="section-title">Uang tunai di laci</div><dl class="kv">
        <dt>Modal awal</dt><dd>${rupiah(s.opening_cash)}</dd>
        <dt>Penjualan tunai</dt><dd>+${rupiah(s.cash_sales)}</dd>
        ${Number(s.cash_refunds) ? html`<dt>Void tunai</dt><dd>−${rupiah(s.cash_refunds)}</dd>` : null}
        <dt>Pemasukan tunai</dt><dd>+${rupiah(s.cash_in)}</dd><dt>Pengeluaran tunai</dt><dd>−${rupiah(s.expenses)}</dd><dt>Setoran tunai</dt><dd>−${rupiah(s.deposits)}</dd>
        <dt><b>Saldo kas akhir</b></dt><dd><b>${rupiah(s.expected_cash)}</b></dd>
        ${s.counted_cash !== null ? html`<dt><b>Uang fisik</b></dt><dd>${rupiah(s.counted_cash)}</dd><dt><b>Selisih</b></dt><dd class=${Number(s.difference) === 0 ? 'plus' : 'minus'}>${Number(s.difference) > 0 ? '+' : ''}${rupiah(s.difference)}</dd>` : null}
      </dl>
      <p class="subtle" style="margin-top:8px">Saldo kas akhir = modal awal + penjualan tunai + pemasukan tunai − pengeluaran tunai − setoran tunai${Number(s.cash_refunds) ? ' − void tunai' : ''}. QRIS dan metode non-tunai tidak masuk laci.</p></section>
      ${(s.by_method || []).some((m) => m.code !== 'cash') ? html`<section class="card card-pad"><div class="section-title">Non-tunai (tidak di laci)</div><dl class="kv">
        ${s.by_method.filter((m) => m.code !== 'cash').map((m) => html`<dt>${m.name} <span class="subtle">(${m.count})</span></dt><dd>${rupiah(m.total)}</dd>`)}
      </dl></section>` : null}
      ${s.close_note ? html`<p class="muted wrap-anywhere">Catatan: ${s.close_note}</p>` : null}
      ${s.entries_by_category?.length ? html`<section class="card card-pad"><div class="section-title">Kas masuk/keluar per kategori</div><dl class="kv">
        ${s.entries_by_category.map((c) => html`<dt>${c.label}${c.category ? ' · ' + c.category : ''} <span class="subtle">(${c.count})</span></dt><dd>${c.type === 'cash_in' ? '+' : '−'}${rupiah(c.total)}</dd>`)}</dl></section>` : null}
      ${s.entries?.length ? html`<section class="card"><div class="card-head"><h3>Riwayat kas masuk/keluar</h3></div><ul class="list">${s.entries.map((e) => html`<li class="list-item static top">
        <div class="grow"><div class="title">${e.label}${e.category ? ' · ' + e.category : ''}</div><div class="meta">${dateTime(e.at)} · ${e.by}</div>${e.note ? html`<div class="meta">${e.note}</div>` : null}</div>
        <b class=${'amount ' + (e.type === 'cash_in' ? 'plus' : 'minus')}>${e.type === 'cash_in' ? '+' : '−'}${rupiah(e.amount)}</b></li>`)}</ul></section>` : null}
    </div>`}
  <//>`;
}

// ================================================================ reports

const GROUPS = [['day', 'Harian'], ['week', 'Mingguan'], ['month', 'Bulanan'], ['product', 'Produk'], ['category', 'Kategori'], ['variant', 'Variasi'], ['addon', 'Add-on'], ['payment', 'Metode bayar'], ['order_type', 'Jenis pesanan'], ['cashier', 'Kasir']];

export function Reports({ query = {} }) {
  const today = todayLocal();
  const [tab, setTab] = useState(query.tab === 'kas' ? 'cash' : 'sales');
  const [from, setFrom] = useState(query.tab === 'kas' ? today : addDays(today, -6));
  const [to, setTo] = useState(today);
  const [group, setGroup] = useState('day');
  const [busy, setBusy] = useState(false);
  const { data, error, loading, reload } = useApi(tab === 'sales' ? 'admin/reports/sales' : null, { from, to, group });
  const timeGroup = ['day', 'week', 'month', 'payment', 'order_type', 'cashier'].includes(group);
  const exportFile = async () => {
    setBusy(true);
    try { await download(tab === 'sales' ? 'admin/reports/export' : 'admin/reports/cash/export', { from, to, group }, tab === 'sales' ? 'laporan-penjualan.xlsx' : 'laporan-kas.xlsx'); } catch (e) { toastError(e); }
    setBusy(false);
  };
  const label = GROUPS.find((g) => g[0] === group)[1];
  return html`<div class="stack-lg">
    <${PageHead} title="Laporan" actions=${html`<${Button} size="sm" icon="download" loading=${busy} onClick=${exportFile}>Excel<//>`} />
    <${Segmented} value=${tab} onChange=${setTab} options=${[{ value: 'sales', label: 'Penjualan' }, { value: 'cash', label: 'Kas masuk/keluar' }]} />
    <section class="card card-pad stack">
      <div class="grid-2"><${Field} label="Dari"><${Input} type="date" value=${from} max=${to} onInput=${setFrom} /><//><${Field} label="Sampai"><${Input} type="date" value=${to} max=${today} onInput=${setTo} /><//></div>
      <div class="chips">
        <button class="chip" onClick=${() => { setFrom(today); setTo(today); }}>Hari ini</button>
        <button class="chip" onClick=${() => { setFrom(addDays(today, -6)); setTo(today); }}>7 hari</button>
        <button class="chip" onClick=${() => { setFrom(today.slice(0, 8) + '01'); setTo(today); }}>Bulan ini</button>
      </div>
      ${tab === 'sales' ? html`<${Field} label="Kelompokkan per"><${Select} value=${group} onChange=${setGroup} options=${GROUPS.map(([v, l]) => ({ value: v, label: l }))} /><//>` : null}
    </section>
    ${tab === 'cash' ? html`<${CashReport} from=${from} to=${to} />` : loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
    <div class="grid-2">
      <div class="card stat"><div class="label">Penjualan bersih</div><div class="value">${rupiah(data.net)}</div></div>
      <div class="card stat"><div class="label">Transaksi</div><div class="value">${data.transactions}</div></div>
      <div class="card stat"><div class="label">Diskon</div><div class="value">${rupiah(data.discount)}</div></div>
      <div class="card stat"><div class="label">Rata-rata</div><div class="value">${rupiah(data.average)}</div></div>
    </div>
    ${data.voided_count ? html`<p class="subtle">${data.voided_count} transaksi di-void (${rupiah(data.voided_total)}) — tidak dihitung.</p>` : null}
    <section class="card">${data.rows.length === 0 ? html`<${Empty} icon="chart" title="Tidak ada penjualan pada periode ini" />` : html`<table class="table rtable">
      ${timeGroup ? html`<colgroup><col /><col style="width:18%" /><col style="width:22%" /><col style="width:24%" /></colgroup>` : html`<colgroup><col /><col style="width:18%" /><col style="width:26%" /></colgroup>`}
      <thead><tr><th>${label}</th>${timeGroup ? html`<th class="num">Transaksi</th><th class="num">Diskon</th><th class="num">Bersih</th>` : html`<th class="num">Terjual</th><th class="num">Penjualan</th>`}</tr></thead>
      <tbody>${data.rows.map((r) => html`<tr><td class="lead">${group === 'day' ? dateOnly(r.label) : group === 'week' ? 'Minggu ' + dateOnly(r.label) : r.label}</td>
        ${timeGroup ? html`<td class="num" data-label="Transaksi">${r.count}</td><td class="num" data-label="Diskon">${rupiah(r.discount)}</td><td class="num" data-label="Bersih"><b>${rupiah(r.net)}</b></td>`
          : html`<td class="num" data-label="Terjual">${qty(r.qty)}</td><td class="num" data-label="Penjualan"><b>${rupiah(r.gross)}</b></td>`}</tr>`)}</tbody>
    </table>`}</section>
    ${!timeGroup ? html`<p class="subtle">Nilai per produk/variasi/add-on adalah sebelum diskon transaksi.</p>` : null}
    <p class="subtle">Semua metode pembayaran (tunai dan non-tunai) dihitung sebagai penjualan. Transaksi manual masuk ke tanggal transaksinya.</p>`}
  </div>`;
}

/** Cash in/out of the drawers outside sales: totals per type and category, every entry with who/when/note. */
function CashReport({ from, to }) {
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('admin/reports/cash', { from, to, type, page });
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<div class=${'stack' + (loading ? ' is-reloading' : '')}>
    <div class="grid-2">
      <div class="card stat"><div class="label">Pemasukan tunai</div><div class="value plus">+${rupiah(data.income)}</div></div>
      <div class="card stat"><div class="label">Pengeluaran tunai</div><div class="value minus">−${rupiah(data.expense)}</div></div>
      <div class="card stat"><div class="label">Setoran tunai</div><div class="value">−${rupiah(data.deposit)}</div></div>
      <div class="card stat"><div class="label">Bersih ke laci</div><div class="value">${Number(data.net) < 0 ? '−' : '+'}${rupiah(Math.abs(Number(data.net)))}</div></div>
    </div>
    <${Chips} value=${type} onChange=${(v) => { setType(v); setPage(1); }} options=${[{ value: '', label: 'Semua' }, { value: 'cash_in', label: 'Pemasukan' }, { value: 'expense', label: 'Pengeluaran' }, { value: 'deposit', label: 'Setoran' }]} />
    ${data.by_category.length ? html`<section class="card"><div class="card-head"><h3>Per kategori</h3></div><table class="table rtable">
      <colgroup><col /><col style="width:18%" /><col style="width:28%" /></colgroup>
      <thead><tr><th>Kategori</th><th class="num">Catatan</th><th class="num">Total</th></tr></thead>
      <tbody>${data.by_category.map((c) => html`<tr><td class="lead">${c.type_label}${c.category ? ' · ' + c.category : ''}</td><td class="num" data-label="Catatan">${c.count}</td>
        <td class="num" data-label="Total"><b class=${c.type === 'cash_in' ? 'plus' : 'minus'}>${c.type === 'cash_in' ? '+' : '−'}${rupiah(c.total)}</b></td></tr>`)}</tbody>
    </table></section>` : null}
    <section class="card">${data.items.length === 0 ? html`<${Empty} icon="wallet" title="Tidak ada kas masuk/keluar pada periode ini" />` : html`<ul class="list">${data.items.map((e) => html`<li class="list-item static top">
      <div class="grow"><div class="title">${e.label}${e.category ? ' · ' + e.category : ''}</div>
        <div class="meta">${dateTime(e.at)} · ${e.by} · ${e.shift_no}</div>${e.note ? html`<div class="meta">${e.note}</div>` : null}</div>
      <b class=${'amount ' + (e.type === 'cash_in' ? 'plus' : 'minus')}>${e.type === 'cash_in' ? '+' : '−'}${rupiah(e.amount)}</b></li>`)}</ul>`}</section>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />
  </div>`;
}

// ================================================================ stock (read-only)

export function StockPage() {
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('');
  const [hist, setHist] = useState(null);
  const { data, error, loading, reload } = useApi('stock', { search: q, status });
  return html`<div>
    <${PageHead} title="Stok" subtitle="Lihat saja. Pembelian dan stok opname dilakukan di aplikasi Inventory." />
    <div class="toolbar">
      <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari bahan…" />
      <${Chips} value=${status} onChange=${setStatus} options=${[{ value: '', label: 'Semua' }, { value: 'low', label: 'Menipis' }, { value: 'out', label: 'Habis' }, { value: 'safe', label: 'Aman' }]} />
    </div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.length === 0 ? html`<${Empty} icon="box" title="Tidak ada bahan" />` : html`
    <ul class="list card">${data.map((s) => html`<li><button class=${'list-item' + (can('stock.history') ? '' : ' static')} onClick=${() => can('stock.history') && setHist(s)}>
      <div class="grow"><div class="title">${s.name}</div><div class="meta">${s.category_name || '—'} · min <${Qty} value=${s.min_stock} unit=${s.unit} />${Number(s.reserved) > 0 ? html` · dipesan QRIS <${Qty} value=${s.reserved} unit=${s.unit} />` : null}</div></div>
      <div class="right"><span class="amount"><${Qty} value=${s.on_hand} unit=${s.unit} /></span><${StockBadge} status=${s.status} /></div>
    </button></li>`)}</ul>`}
    ${hist ? html`<${HistorySheet} item=${hist} onClose=${() => setHist(null)} />` : null}
  </div>`;
}

function HistorySheet({ item, onClose }) {
  const [page, setPage] = useState(1);
  const { data, error, loading } = useApi(`stock/${item.id}/movements`, { page });
  return html`<${Sheet} title=${'Riwayat stok · ' + item.name} onClose=${onClose}>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} />` : data.items.length === 0 ? html`<${Empty} icon="clock" title="Belum ada pergerakan" />` : html`
    <section class="card">${data.items.map((m) => html`<${MoveRow} title=${movementTitle(m) + (m.source_module === 'pos' ? ' (POS)' : '')} change=${m.qty_change} unit=${item.unit}
      before=${m.balance_before} after=${m.balance_after} meta=${[[dateTime(m.at), m.by].filter(Boolean).join(' · '), m.source_ref].filter(Boolean)} />`)}</section>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  <//>`;
}

// ================================================================ settings: general · payment methods · reset

function SettingsTabs({ on }) {
  if (!can('settings.manage')) return null;
  return html`<${SubNav} items=${[
    { href: '#/bo/pengaturan', label: 'Umum', on: on === 'umum' },
    { href: '#/bo/pembayaran', label: 'Metode Pembayaran', on: on === 'bayar' },
    { href: '#/bo/reset', label: 'Reset Data', on: on === 'reset' },
  ]} />`;
}

export function PaymentMethodsPage() {
  const { data, error, loading, reload } = useApi('admin/payment-methods');
  const [edit, setEdit] = useState(null);
  const [del, setDel] = useState(null);
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const owner = can('settings.manage');
  const after = (list) => { session.me.payment_methods = list; return reload(); };
  const toggle = async (m, on) => { await after(await api('admin/payment-methods/' + m.code, { method: 'PUT', body: { is_active: on } })); toast(on ? m.name + ' aktif di kasir.' : m.name + ' dimatikan.', 'success'); };
  const move = async (i, d) => {
    const codes = data.map((m) => m.code);
    const j = i + d;
    if (j < 0 || j >= codes.length) return;
    [codes[i], codes[j]] = [codes[j], codes[i]];
    await after(await api('admin/payment-methods/order', { method: 'PUT', body: { codes } }));
  };
  return html`<div>
    <${PageHead} title=${owner ? 'Pengaturan' : 'Metode Pembayaran'} actions=${owner ? html`<${Button} kind="primary" size="sm" icon="plus" onClick=${() => setEdit({})}>Metode<//>` : null} />
    <${SettingsTabs} on="bayar" />
    ${!owner ? html`<${Alert} kind="info">Hanya Owner yang dapat mengubah metode pembayaran.<//>` : html`<p class="subtle" style="margin-bottom:10px">Metode yang aktif langsung muncul di layar kasir, sesuai urutan di sini.</p>`}
    <ul class="list card">${data.map((m, i) => html`<li class="list-item static" key=${m.code}>
      ${owner ? html`<${MoveButtons} name=${m.name} first=${i === 0} last=${i === data.length - 1} onMove=${(d) => move(i, d)} />` : null}
      <div class="grow">
        <div class="title">${m.name}</div>
        <div class="meta">${m.is_locked ? 'Metode bawaan, selalu aktif dan tidak bisa diubah' : m.gateway ? m.gateway.message || 'Pembayaran diperiksa otomatis oleh penyedia' : 'Kasir memastikan pembayaran diterima'}</div>
      </div>
      ${m.is_locked ? html`<${Badge} kind="success">Selalu aktif<//>` : m.gateway ? html`<${Badge} kind=${m.is_active ? 'success' : ''}>${m.gateway.label}<//>` : html`
        ${owner ? html`<${Button} size="sm" kind="ghost" class="btn-icon" icon="edit" aria-label=${'Ubah ' + m.name} onClick=${() => setEdit(m)} />` : null}
        <${Toggle} label=${'Aktifkan ' + m.name} checked=${m.is_active} disabled=${!owner} onChange=${(on) => toggle(m, on)} />`}
    </li>`)}</ul>

    ${edit ? html`<${MethodSheet} method=${edit} onClose=${() => setEdit(null)} onSaved=${(list) => { setEdit(null); after(list); }} onDelete=${(m) => { setEdit(null); setDel(m); }} />` : null}
    ${del ? html`<${ConfirmSheet} title=${'Hapus ' + del.name + '?'} kind="danger" confirmLabel="Hapus" onClose=${() => setDel(null)}
      message="Metode hilang dari kasir dan pengaturan. Transaksi lama tetap menampilkan nama metode ini."
      onConfirm=${async () => { after(await api('admin/payment-methods/' + del.code, { method: 'DELETE' })); toast('Metode dihapus.', 'success'); }} />` : null}
  </div>`;
}

function MethodSheet({ method, onClose, onSaved, onDelete }) {
  const isNew = !method.code;
  const [f, setF] = useState({ name: method.name || '', instructions: method.instructions || '', is_active: method.is_active ?? true });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const list = await api(isNew ? 'admin/payment-methods' : 'admin/payment-methods/' + method.code, { method: isNew ? 'POST' : 'PUT', body: f });
      toast('Metode pembayaran disimpan.', 'success');
      onSaved(list);
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Metode pembayaran baru' : 'Ubah ' + method.name} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => setF({ ...f, name: v })} maxlength="40" placeholder="Mis. Transfer BCA, Debit, GoPay" invalid=${!!fields.name} /><//>
      <${Field} label="Petunjuk di layar kasir (opsional)" hint="Misalnya nomor rekening atau langkah pengecekan."><${Textarea} value=${f.instructions} onInput=${(v) => setF({ ...f, instructions: v })} maxlength="500" /><//>
      <${Switch} label="Aktif di kasir" checked=${f.is_active} onChange=${(v) => setF({ ...f, is_active: v })} />
      ${fields.is_active ? html`<${Alert} kind="danger">${fields.is_active}<//>` : null}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${!isNew && !method.is_system ? html`<div><${Button} size="sm" kind="danger" icon="trash" onClick=${() => onDelete(method)}>Hapus metode<//></div>` : null}
    </div>
  <//>`;
}

/** The receipt exactly as it will be printed, redrawn while the Owner types. */
function ReceiptPreview({ settings }) {
  const ref = useRef(null);
  const [h, setH] = useState(420);
  const paper = Number(settings.paper_width) === 80 ? 80 : 58;
  const doc = useMemo(() => receiptPreviewDoc(settings), [settings.store_name, settings.store_address, settings.store_phone, settings.receipt_footer, settings.receipt_show_logo, paper]);
  const fit = () => { const b = ref.current?.contentDocument?.body; if (b) setH(Math.ceil(b.getBoundingClientRect().height) + 2); };
  useEffect(() => {
    const d = ref.current?.contentDocument;
    if (!d) return;
    d.open();
    d.write(doc);
    d.close();
    fit();
    Array.from(d.images).forEach((i) => { i.onload = fit; i.onerror = fit; });
  }, [doc]);
  return html`<div class="receipt-preview" aria-label="Contoh struk">
    <b>Contoh struk (${paper} mm)</b>
    <div class="paper" style=${`width:${paperContentMm(paper) + 8}mm`}><iframe ref=${ref} title="Contoh struk" tabindex="-1" style=${`width:100%;height:${h}px`} /></div>
    <span class="subtle">Berubah langsung saat Anda mengetik.</span>
  </div>`;
}

const SETTING_KEYS = ['store_name', 'store_address', 'store_phone', 'receipt_footer', 'receipt_show_logo', 'paper_width', 'auto_print', 'require_shift', 'cashier_can_discount', 'cashier_can_void'];

export function SettingsPage() {
  const { data, error, reload } = useApi(allOutlets() ? null : 'admin/settings');
  if (allOutlets()) return html`<div class="stack-lg"><div><${PageHead} title="Pengaturan" /><${SettingsTabs} on="umum" /></div><${ChooseOutlet} what="mengubah pengaturannya" /></div>`;
  if (!data) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} />`;
  return html`<${SettingsForm} data=${data} reload=${reload} />`;
}

function SettingsForm({ data, reload }) {
  const pick = (o) => Object.fromEntries(SETTING_KEYS.map((k) => [k, o[k]]));
  const [f, setF, draft] = useDraft('pengaturan-pos', pick(data));
  const set = (x) => setF((y) => ({ ...y, ...x }));
  const changed = SETTING_KEYS.some((k) => data[k] !== f[k]);
  const save = async () => {
    const r = await api('admin/settings', { method: 'PUT', body: f });
    setF(pick(r));
    draft.clear();
    session.me.settings = { ...session.me.settings, ...pick(r) };
    await reload();
    toast('Pengaturan disimpan.', 'success');
  };
  return html`<div class="stack-lg">
    <div><${PageHead} title="Pengaturan" subtitle="Pengguna dan hak akses diatur di Portal." /><${SettingsTabs} on="umum" /></div>
    <${DraftNote} draft=${draft} onReset=${() => setF(pick(data))} />
    <section class="card card-pad stack"><div><h3>Struk</h3>${outlet().items.length > 1 ? html`<span class="subtle">Khusus cabang ${outlet().current.name}</span>` : null}</div>
      <div class="receipt-edit">
        <div class="stack">
          <${Field} label="Nama usaha"><${Input} value=${f.store_name} onInput=${(v) => set({ store_name: v })} maxlength="80" /><//>
          <${Field} label="Alamat"><${Input} value=${f.store_address} onInput=${(v) => set({ store_address: v })} maxlength="200" /><//>
          <${Field} label="Telepon"><${Input} value=${f.store_phone} onInput=${(v) => set({ store_phone: v })} maxlength="40" /><//>
          <${Field} label="Tulisan di bawah struk"><${Input} value=${f.receipt_footer} onInput=${(v) => set({ receipt_footer: v })} maxlength="200" /><//>
          <${Field} label="Ukuran kertas struk"><${Segmented} value=${String(f.paper_width)} onChange=${(v) => set({ paper_width: Number(v) })} options=${[{ value: '58', label: '58 mm' }, { value: '80', label: '80 mm' }]} /><//>
          <${Switch} label="Logo di struk" checked=${f.receipt_show_logo} onChange=${(v) => set({ receipt_show_logo: v })} />
          <${Switch} label="Cetak struk otomatis setelah bayar" checked=${f.auto_print} onChange=${(v) => set({ auto_print: v })} />
        </div>
        <${ReceiptPreview} settings=${f} />
      </div>
    </section>
    <section class="card card-pad stack"><div><h3>Kasir</h3>${outlet().items.length > 1 ? html`<span class="subtle">Berlaku untuk semua cabang</span>` : null}</div>
      <${Switch} label="Wajib buka shift sebelum berjualan" hint="Untuk menghitung uang di laci." checked=${f.require_shift} onChange=${(v) => set({ require_shift: v })} />
      <${Switch} label="Kasir boleh memberi diskon" hint=${f.cashier_can_discount ? 'Tombol "Tambah diskon" tampil di layar kasir.' : 'Tombol diskon tidak tampil di layar kasir.'} checked=${f.cashier_can_discount} onChange=${(v) => set({ cashier_can_discount: v })} />
      <${Switch} label="Kasir boleh void transaksi lunas" hint="Tetap wajib alasan." checked=${f.cashier_can_void} onChange=${(v) => set({ cashier_can_void: v })} />
    </section>
    <div class="sticky-foot"><${Button} kind="primary" block disabled=${!changed} onClick=${save}>Simpan pengaturan<//></div>
  </div>`;
}

const RESET_OPTIONS = [
  { key: 'transactions', label: 'Transaksi penjualan', hint: 'Semua transaksi, item, pembayaran, dan QRIS yang menunggu. Stok tidak dikembalikan; riwayat stok penjualan tetap ada di Inventory.' },
  { key: 'shifts', label: 'Shift kasir', hint: 'Semua shift, kas keluar/masuk, dan setoran — termasuk shift yang sedang terbuka (kasir perlu membuka shift baru).' },
  { key: 'audit_logs', label: 'Log aktivitas POS', hint: 'Catatan siapa melakukan apa. Reset ini sendiri tetap dicatat.' },
];

export function ResetPage() {
  const counts = useApi(allOutlets() ? null : 'admin/settings/reset');
  const [sel, setSel] = useState([]);
  const [word, setWord] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [done, setDone] = useState(null);
  const all = sel.length === RESET_OPTIONS.length;
  const go = async () => {
    setBusy(true);
    setErr(null);
    try { setDone(await api('admin/settings/reset', { method: 'POST', body: { targets: sel, confirm: word } })); setSel([]); setWord(''); counts.reload(); } catch (e) { setErr(e); }
    setBusy(false);
  };
  if (allOutlets()) return html`<div class="stack-lg"><div><${PageHead} title="Pengaturan" /><${SettingsTabs} on="reset" /></div><${ChooseOutlet} what="mereset datanya" /></div>`;
  return html`<div class="stack-lg">
    <div><${PageHead} title="Pengaturan" /><${SettingsTabs} on="reset" /></div>
    ${done ? html`<${Alert} kind="success"><b>Data dihapus.</b> ${Object.entries(done.deleted).map(([k, n]) => (RESET_OPTIONS.find((o) => o.key === k)?.label || k) + ': ' + n).join(' · ')}<//>` : null}
    <section class="card danger-zone">
      <div class="card-head"><h3>Reset Data POS</h3></div>
      <div class="card-body stack">
        <${Alert} kind="danger">Data yang dipilih${outlet().items.length > 1 ? html` di cabang <b>${outlet().current.name}</b>` : null} <b>dihapus permanen</b>. Unduh laporan Excel dulu jika masih dibutuhkan. Produk, menu, resep, metode pembayaran, dan pengaturan tidak ikut terhapus.<//>
        ${counts.loading && !counts.data ? html`<${Loading} rows="2" />` : counts.error ? html`<${ErrorBox} error=${counts.error} />` : html`<div>
          <label class="reset-opt" style="border-bottom:1px solid var(--line)"><input type="checkbox" checked=${all} onChange=${(e) => setSel(e.currentTarget.checked ? RESET_OPTIONS.map((o) => o.key) : [])} /><b>Pilih semua</b><span>Semua data POS di bawah ini.</span></label>
          ${RESET_OPTIONS.map((o) => html`<label class="reset-opt" key=${o.key}>
            <input type="checkbox" checked=${sel.includes(o.key)} onChange=${(e) => setSel(e.currentTarget.checked ? [...sel, o.key] : sel.filter((x) => x !== o.key))} />
            <b>${o.label} <span class="subtle" style="font-weight:600">· ${counts.data[o.key] ?? 0} data</span></b><span>${o.hint}</span>
          </label>`)}
        </div>`}
        ${sel.includes('shifts') && counts.data?.open_shifts ? html`<${Alert} kind="warning">${counts.data.open_shifts} shift masih terbuka dan akan ikut terhapus.<//>` : null}
        ${all ? html`<${Alert} kind="danger"><b>Reset seluruh data POS.</b> Semua transaksi, shift, dan log aktivitas POS akan hilang dan tidak dapat dikembalikan.<//>` : null}
        ${sel.length ? html`<${Field} label="Ketik HAPUS untuk mengonfirmasi" error=${errorFields(err).confirm}><${Input} value=${word} onInput=${setWord} autocomplete="off" placeholder="HAPUS" /><//>` : null}
        <${ErrorBox} error=${err && !errorFields(err).confirm ? err : null} />
        <div><${Button} kind="danger" icon="trash" loading=${busy} disabled=${!sel.length || word.trim().toUpperCase() !== 'HAPUS'} onClick=${go}>Hapus permanen<//></div>
        <p class="subtle">Data pembelian, Request Order, dan riwayat stok direset di aplikasi Inventory → Pengaturan.</p>
      </div>
    </section>
  </div>`;
}

// ================================================================ activity log

const ACTION_LABELS = {
  'transaction.created': 'Transaksi kasir', 'transaction.manual_created': 'Transaksi manual', 'transaction.qris_confirmed': 'QRIS dikonfirmasi',
  'transaction.cancelled': 'Tagihan dibatalkan', 'transaction.voided': 'Transaksi di-void', 'transaction.reprinted': 'Struk dicetak ulang',
  'shift.opened': 'Shift dibuka', 'shift.closed': 'Shift ditutup', 'shift.cash_expense': 'Pengeluaran tunai', 'shift.cash_deposit': 'Setoran tunai', 'shift.cash_cash_in': 'Pemasukan tunai',
  'cash_category.created': 'Kategori kas ditambah', 'cash_category.updated': 'Kategori kas diubah', 'cash_category.deleted': 'Kategori kas dihapus',
  'product.created': 'Produk ditambah', 'product.updated': 'Produk diubah', 'product.availability': 'Ketersediaan produk', 'product.photo': 'Foto produk', 'product.addon_overrides': 'Add-on produk',
  'product.archived': 'Produk diarsipkan', 'product.restored': 'Produk diaktifkan', 'variant.created': 'Variasi ditambah', 'variant.updated': 'Variasi diubah', 'variant.archived': 'Variasi diarsipkan',
  'addon.created': 'Add-on ditambah', 'addon.updated': 'Add-on diubah', 'addon.archived': 'Add-on diarsipkan', 'addon_group.created': 'Grup add-on ditambah', 'addon_group.updated': 'Grup add-on diubah',
  'addon_group.categories': 'Grup add-on ke kategori', 'bom.updated': 'Resep diubah', 'category.created': 'Kategori ditambah', 'category.updated': 'Kategori diubah', 'category.deleted': 'Kategori dihapus',
  'category.addon_groups': 'Add-on kategori', 'payment_method.created': 'Metode bayar ditambah', 'payment_method.updated': 'Metode bayar diubah', 'payment_method.deleted': 'Metode bayar dihapus',
  'payment_method.reordered': 'Urutan metode bayar', 'payment_method.qris_image': 'Gambar QRIS', 'settings.updated': 'Pengaturan diubah', 'report.exported': 'Laporan diunduh', 'data.reset': 'Reset data',
};

export function AuditLog() {
  const [action, setAction] = useState('');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('admin/audit-logs', { action, page });
  return html`<div>
    <${PageHead} title="Log Aktivitas" />
    <div class="toolbar"><${Select} value=${action} onChange=${(v) => { setAction(v); setPage(1); }} options=${[['', 'Semua aktivitas'], ['transaction.', 'Transaksi'], ['shift.', 'Shift'], ['product', 'Produk & variasi'], ['addon', 'Add-on'], ['bom.', 'Resep'], ['category.', 'Kategori'], ['payment_method.', 'Metode bayar'], ['settings.', 'Pengaturan'], ['cash_category.', 'Kategori kas'], ['data.', 'Reset data'], ['report.', 'Unduh laporan']].map(([v, l]) => ({ value: v, label: l }))} aria-label="Jenis" /></div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0 ? html`<${Empty} icon="shield" title="Belum ada aktivitas" />` : html`
    <ul class="list card">${data.items.map((a) => html`<li class="list-item static top"><div class="grow">
      <div class="title">${ACTION_LABELS[a.action] || a.action}${a.target ? html` · <span class="muted">${a.target}</span>` : null}</div>
      <div class="meta">${dateTime(a.at)} · ${a.actor || 'Sistem'}</div>
      ${a.context ? html`<details class="meta"><summary style="cursor:pointer">Detail</summary><div style="font-family:ui-monospace,monospace;font-size:12px;overflow-wrap:anywhere">${JSON.stringify(a.context)}</div></details>` : null}
    </div></li>`)}</ul>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

// ================================================================ cash categories (Owner/Admin)

/**
 * Categories the cashier picks when recording cash in/out during a shift. Owner/Admin add, rename,
 * switch on/off; a category already used is never deleted (switch it off instead).
 */
export function CashCategoriesPage() {
  const { data, error, loading, reload } = useApi('admin/cash-categories');
  const [edit, setEdit] = useState(null);
  const [del, setDel] = useState(null);
  if (loading && !data) return html`<div class="stack-lg"><${PageHead} title="Kategori Kas" /><${Loading} rows="5" /></div>`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const toggle = async (c, on) => {
    await api('admin/cash-categories/' + c.id, { method: 'PUT', body: { is_active: on } });
    toast(c.name + (on ? ' aktif.' : ' dinonaktifkan.'), 'success');
    await reload();
  };
  const section = (kind, title, hint) => {
    const list = data.filter((c) => c.kind === kind);
    return html`<section class="card">
      <div class="card-head"><div><h3>${title}</h3><div class="subtle">${hint}</div></div><${Button} size="sm" icon="plus" onClick=${() => setEdit({ kind })}>Tambah<//></div>
      ${list.length === 0 ? html`<${Empty} icon="wallet" title="Belum ada kategori" />` : html`<ul class="list">${list.map((c) => html`<li class="list-item static" key=${c.id}>
        <div class="grow"><div class="title">${c.name}${c.is_active ? null : html` <${Badge}>Nonaktif<//>`}</div><div class="meta">${c.used ? 'Dipakai ' + c.used + '×' : 'Belum dipakai'}</div></div>
        <${Button} size="sm" kind="ghost" icon="edit" aria-label=${'Ubah ' + c.name} onClick=${() => setEdit(c)} />
        <${Toggle} label=${'Aktifkan ' + c.name} checked=${c.is_active} onChange=${(on) => toggle(c, on)} />
      </li>`)}</ul>`}
    </section>`;
  };
  return html`<div class="stack-lg">
    <${PageHead} title="Kategori Kas" subtitle="Pilihan kategori untuk kasir saat mencatat uang tunai masuk/keluar selama shift. Kasir tidak dapat mengubahnya." />
    ${section('expense', 'Pengeluaran', 'Mis. biaya kurir, kebutuhan operasional.')}
    ${section('income', 'Pemasukan', 'Mis. tambahan modal, pemasukan tunai lainnya.')}
    <p class="subtle">Kategori yang sudah dipakai tidak dapat dihapus agar riwayat kas tetap utuh — nonaktifkan saja. Nama di riwayat lama tetap seperti saat dicatat.</p>
    ${edit ? html`<${CashCategorySheet} cat=${edit} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); reload(); }} onDelete=${(c) => { setEdit(null); setDel(c); }} />` : null}
    ${del ? html`<${ConfirmSheet} title=${'Hapus ' + del.name + '?'} kind="danger" confirmLabel="Hapus" onClose=${() => setDel(null)}
      message="Kategori ini belum pernah dipakai, jadi dapat dihapus."
      onConfirm=${async () => { await api('admin/cash-categories/' + del.id, { method: 'DELETE' }); toast('Kategori dihapus.', 'success'); reload(); }} />` : null}
  </div>`;
}

function CashCategorySheet({ cat, onClose, onSaved, onDelete }) {
  const isNew = !cat.id;
  const [name, setName] = useState(cat.name || '');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const label = cat.kind === 'income' ? 'pemasukan' : 'pengeluaran';
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(isNew ? 'admin/cash-categories' : 'admin/cash-categories/' + cat.id, { method: isNew ? 'POST' : 'PUT', body: isNew ? { kind: cat.kind, name } : { name } });
      toast('Kategori disimpan.', 'success');
      onSaved();
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${isNew ? 'Kategori ' + label + ' baru' : 'Ubah kategori'} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!name.trim()} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Field} label="Nama kategori" error=${fields.name}><${Input} value=${name} onInput=${setName} maxlength="60" placeholder=${cat.kind === 'income' ? 'Mis. Tambahan modal' : 'Mis. Biaya kurir'} invalid=${!!fields.name} /><//>
      ${!isNew && cat.used ? html`<p class="subtle">Sudah dipakai ${cat.used}×. Riwayat lama tetap menampilkan nama saat dicatat.</p>` : null}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${!isNew && !cat.used ? html`<div><${Button} size="sm" kind="danger" icon="trash" onClick=${() => onDelete(cat)}>Hapus kategori<//></div>` : null}
    </div>
  <//>`;
}
