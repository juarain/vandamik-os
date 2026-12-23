// POS / KASIR — touchscreen cashier screen.
import { html, useState, useEffect, useMemo, useReducer, useCallback, useRef, api, session, can, rupiah, toast, toastError, timeOnly, todayLocal, ApiError, outlet, allOutlets } from '../lib.js';
import { Icon, Button, Sheet, Badge, Alert, Empty, Loading, ErrorBox, StockBadge, Chips, ConfirmSheet, Segmented, Qty, PortalLinks, OutletPicker, ChooseOutlet } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';
import { Keypad, KeypadSheet, TextKeyboardHost, TouchText, openTextKeyboard, vkbEnabled, setVkbEnabled } from '../keyboard.js';
import { cartReducer, indexMenu, cartTotals, ProductSheet, CartLines, ShortageBox, DiscountSheet, PaymentSheet, QrisWaiting, DoneSheet, lineLabel, ORDER_TYPES, methodName, useCartGuard, soldOutInfo } from '../order.js';
import { printReceipt } from '../print.js';

const LOGO = 'assets/logo.png';
const CART_KEY = 'vdos-pos-cart';
const TYPE_KEY = 'vdos-pos-order-type';

function saved() {
  try { return JSON.parse(localStorage.getItem(CART_KEY) || 'null') || { cart: [], discount: null }; } catch { return { cart: [], discount: null }; }
}
/** The last chosen order type stays selected (most orders in a row are the same type). */
function savedType() {
  try { const t = localStorage.getItem(TYPE_KEY); return ORDER_TYPES.some((o) => o.value === t) ? t : 'dine_in'; } catch { return 'dine_in'; }
}

export function Kasir() {
  // Selling is always in one outlet.
  if (allOutlets()) return html`<div class="state-page"><div class="state-card stack"><${ChooseOutlet} what="membuka kasir" /><div style="display:flex;justify-content:center"><${OutletPicker} /></div><a class="btn" href="#/bo">Ke Backoffice</a></div></div>`;
  return html`<${KasirScreen} />`;
}

function KasirScreen() {
  const [menuRaw, setMenuRaw] = useState(null);
  const [menuErr, setMenuErr] = useState(null);
  const [shift, setShift] = useState(session.me.shift);
  const initial = useMemo(saved, []);
  const [cart, dispatch] = useReducer(cartReducer, initial.cart);
  const [discount, setDiscount] = useState(initial.discount);
  const [orderType, setOrderType] = useState(savedType);
  const [category, setCategory] = useState('popular');
  const [search, setSearch] = useState('');
  const [sheet, setSheet] = useState(null);
  const [cartError, setCartError] = useState(null);
  const [done, setDone] = useState(null);
  const [pending, setPending] = useState([]);
  const [, bump] = useState(0); // re-render after fresh payment methods arrive
  const lastLoad = useRef(0);

  // A failed BACKGROUND refresh keeps the menu on screen (only a first load that fails shows an error page).
  const loadMenu = useCallback(() => { lastLoad.current = Date.now(); return api('menu').then((m) => { setMenuRaw(m); setMenuErr(null); }).catch(setMenuErr); }, []);
  const loadPending = useCallback(() => api('transactions/pending').then(setPending).catch(() => {}), []);
  // Payment methods and settings the Owner changes reach this screen without a reload.
  const loadMe = useCallback(() => api('me').then((m) => { session.me.payment_methods = m.payment_methods; session.me.settings = m.settings; session.me.user = m.user; bump((n) => n + 1); }).catch(() => {}), []);
  useEffect(() => {
    loadMenu(); loadPending();
    const t = setInterval(() => { loadMenu(); loadPending(); loadMe(); }, 60000);
    // Back to this tab/app (e.g. after a stock opname in Inventory): fresh stock at once.
    const back = () => { if (document.visibilityState === 'visible' && Date.now() - lastLoad.current > 10000) { loadMenu(); loadPending(); } };
    document.addEventListener('visibilitychange', back);
    window.addEventListener('focus', back);
    return () => { clearInterval(t); document.removeEventListener('visibilitychange', back); window.removeEventListener('focus', back); };
  }, []);
  // The cart survives a refresh or a closed tab on this device.
  useEffect(() => { try { localStorage.setItem(CART_KEY, JSON.stringify({ cart, discount })); } catch {} }, [cart, discount]);
  useEffect(() => { try { localStorage.setItem(TYPE_KEY, orderType); } catch {} }, [orderType]);
  useEffect(() => { setCartError(null); }, [cart]);

  // "Kasir boleh memberi diskon" off = no discount on this screen at all, also one picked before.
  const mayDiscount = !!session.me.settings.cashier_can_discount && can('discount.apply');
  useEffect(() => { if (!mayDiscount && discount) setDiscount(null); }, [mayDiscount, discount]);

  const menu = useMemo(() => (menuRaw ? indexMenu(menuRaw) : null), [menuRaw]);
  const guard = useCartGuard(cart, dispatch, menu);
  const totals = menu ? cartTotals(cart, menu, discount) : { subtotal: 0, discount: 0, total: 0, count: 0 };
  const needShift = session.me.settings.require_shift && !shift;

  const header = html`<header class="kasir-top">
      <img class="logo" src=${LOGO} alt="Van Damik POS" width="44" height="44" />
      <div class="who grow"><b>${outlet().items.length > 1 ? outlet().current.name : session.me.settings.store_name || 'Van Damik POS'}</b><span>${session.me.user.name.split(' ')[0]} · ${shift ? 'Shift buka ' + timeOnly(shift.opened_at) : 'Shift tutup'}</span></div>
      ${pending.length && menu ? html`<button class="btn pill" onClick=${() => setSheet({ kind: 'pending' })}><${Icon} name="qr" /><span class="lbl">QRIS menunggu</span><span class="dot">${pending.length}</span></button>` : null}
      <button class="btn" onClick=${() => setSheet({ kind: 'history' })} aria-label="Transaksi"><${Icon} name="receipt" /><span class="lbl">Transaksi</span></button>
      <button class="btn" onClick=${() => setSheet({ kind: 'stock' })} aria-label="Stok"><${Icon} name="box" /><span class="lbl">Stok</span></button>
      <button class="btn" onClick=${() => setSheet({ kind: 'menu' })} aria-label="Menu"><${Icon} name="list" /><span class="lbl">Menu</span></button>
    </header>`;
  // Sheets that do not need the menu: usable while the menu is still loading.
  const commonSheets = html`
    ${sheet?.kind === 'history' ? html`<${HistorySheet} onClose=${() => setSheet(null)} />` : null}
    ${sheet?.kind === 'stock' ? html`<${StockSheet} onClose=${() => setSheet(null)} />` : null}
    ${sheet?.kind === 'menu' ? html`<${KasirMenu} shift=${shift} onClose=${() => setSheet(null)} onShift=${(k) => setSheet({ kind: k })} />` : null}
    ${sheet?.kind === 'open-shift' ? html`<${KeypadSheet} title="Buka shift — modal awal" prefix="Rp" hint="Uang tunai yang ada di laci saat shift dimulai." onClose=${() => setSheet(null)}
      onDone=${async (v) => { try { const s = await api('shifts', { method: 'POST', body: { opening_cash: v || '0' } }); setShift(s); session.me.shift = s; setSheet(null); toast('Shift dibuka.', 'success'); } catch (e) { if (e.code === 'attendance_required') setSheet({ kind: 'ops-gate', error: e }); else toastError(e); } }} />` : null}
    ${sheet?.kind === 'ops-gate' ? html`<${OpsGateSheet} error=${sheet.error} onClose=${() => setSheet(null)} />` : null}
    ${sheet?.kind === 'cash-entry' ? html`<${CashEntrySheet} shift=${shift} onClose=${() => setSheet(null)} onDone=${(s) => { setShift(s); session.me.shift = s; setSheet({ kind: 'menu' }); }} />` : null}
    ${sheet?.kind === 'close-shift' ? html`<${CloseShiftSheet} shift=${shift} onClose=${() => setSheet(null)} onDone=${() => { setShift(null); session.me.shift = null; setSheet(null); }} onFresh=${(x) => { setShift(x); session.me.shift = x; }} />` : null}
    ${needShift && !sheet && !done && cart.length === 0 ? html`<${OpenShiftPrompt} onOpen=${() => setSheet({ kind: 'open-shift' })} onShift=${(x) => { setShift(x); session.me.shift = x; }} />` : null}
    <${TextKeyboardHost} />`;

  if (menuErr && !menu) return html`<div class="state-page"><div class="state-card"><${ErrorBox} error=${menuErr} onRetry=${loadMenu} /></div></div>`;
  // First load: the real header and a skeleton of the same layout — no jump when the menu arrives.
  if (!menu) return html`<div class="kasir" aria-busy="true">${header}<${KasirSkeleton} />${commonSheets}</div>`;

  const inCart = {};
  cart.forEach((l) => { inCart[l.product_id] = (inCart[l.product_id] || 0) + l.qty; });
  const term = search.trim().toLowerCase();
  const hasPopular = menu.products.some((p) => p.is_popular);
  const cat = category === 'popular' && !hasPopular ? 'all' : category; // no flash of an empty "Populer" list
  const products = menu.products.filter((p) => {
    if (term) return p.name.toLowerCase().includes(term);
    if (cat === 'popular') return p.is_popular;
    if (cat === 'all') return true;
    return String(p.category_id) === String(cat);
  });
  const cats = [
    ...(hasPopular ? [{ value: 'popular', label: '★ Populer' }] : []),
    { value: 'all', label: 'Semua' },
    ...menu.categories.map((c) => ({ value: c.id, label: c.name })),
  ];

  const tapProduct = (p) => {
    if (!p.available) {
      if (p.sold_out_reason === 'manual') { toast(p.name + ' sedang ditandai Habis oleh Owner/Admin (Backoffice → Produk → Tersedia dijual).', 'error'); return; }
      guard.explain(soldOutInfo(p, menu));
      return;
    }
    if (!p.requires_choice) { guard.tryDispatch({ type: 'add', line: { product_id: p.id, variant_id: null, qty: 1, addons: [], note: '' } }); return; }
    setSheet({ kind: 'product', product: p });
  };

  const order = {
    items: cart.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, qty: l.qty, note: l.note || undefined, addons: l.addons })),
    discount: discount && discount.type !== 'none' ? discount : undefined,
    order_type: orderType,
  };

  const finish = (t) => {
    setSheet(null);
    dispatch({ type: 'clear' });
    setDiscount(null);
    setDone(t);
    loadMenu();
    loadPending();
    api('shifts/current').then((r) => setShift(r.shift)).catch(() => {});
  };
  const stockError = (e) => { setSheet(null); setCartError(e); loadMenu(); loadPending(); if (window.innerWidth < 900) setSheet({ kind: 'cart' }); };

  const cartPanel = html`<${CartPanel} cart=${cart} dispatch=${guard.tryDispatch} menu=${menu} totals=${totals} discount=${discount} setDiscountSheet=${() => setSheet({ kind: 'discount' })}
    orderType=${orderType} setOrderType=${setOrderType} error=${cartError}
    onEdit=${(l) => setSheet({ kind: 'product', product: menu.productById[l.product_id], edit: l })}
    onPay=${() => { if (needShift) { setSheet({ kind: 'open-shift' }); return; } setSheet({ kind: 'pay' }); loadMe(); }}
    mayDiscount=${mayDiscount} />`;

  return html`<div class="kasir">
    ${header}
    <div class="kasir-body">
      <div class="kasir-menu">
        <div class="kasir-tools">
          <div class="kasir-search">
            ${vkbEnabled()
              ? html`<button type="button" class=${'fake-input' + (search ? ' has' : '')} onClick=${() => openTextKeyboard({ label: 'Cari produk', value: search, onInput: setSearch, maxLength: 40 })}><${Icon} name="search" />${search || 'Cari produk…'}</button>`
              : html`<div class="search grow"><${Icon} name="search" /><input class="input" type="search" placeholder="Cari produk…" value=${search} onInput=${(e) => setSearch(e.currentTarget.value)} /></div>`}
            ${search ? html`<${Button} icon="x" aria-label="Hapus pencarian" onClick=${() => setSearch('')} />` : null}
          </div>
          ${!term ? html`<${Chips} value=${cat} onChange=${setCategory} options=${cats} label="Kategori" />` : null}
        </div>
        ${needShift ? html`<div style="padding:0 12px 8px"><${Alert} kind="warning"><div class="between"><span>Buka shift dulu sebelum menerima pembayaran.</span><${Button} size="sm" kind="primary" onClick=${() => setSheet({ kind: 'open-shift' })}>Buka shift<//></div><//></div>` : null}
        ${menuErr ? html`<div style="padding:0 12px 8px"><${Alert} kind="warning"><div class="between"><span>Menu & stok belum bisa diperbarui (koneksi). Data terakhir tetap dipakai.</span><${Button} size="sm" onClick=${loadMenu}>Coba lagi<//></div><//></div>` : null}
        <div class="product-grid">
          ${products.length === 0 ? html`<div style="grid-column:1/-1"><${Empty} icon="search" title=${term ? 'Produk tidak ditemukan' : 'Belum ada produk'}>${term ? 'Coba kata lain.' : 'Owner/Admin menambahkan produk di Backoffice.'}<//></div>` : null}
          ${products.map((p) => html`<button type="button" class=${'pcard' + (p.available ? '' : ' soldout')} onClick=${() => tapProduct(p)} aria-label=${p.name + (p.available ? '' : ' (habis)')}>
            <div class="ph">${p.photo ? html`<img src=${'uploads/products/' + p.photo} alt="" loading="lazy" />` : html`<span class="ini">${p.name.slice(0, 1).toUpperCase()}</span>`}
              ${!p.available ? html`<div class="why">${p.sold_out_reason === 'manual' ? 'Ditandai habis' : 'Kurang: ' + (p.short || []).map((s) => s.name).join(', ')}</div>` : null}</div>
            ${!p.available ? html`<span class="tag"><${Badge} kind="danger">Habis<//></span>` : p.is_popular && cat !== 'popular' ? html`<span class="tag"><${Badge} kind="brand" plain>★ Populer<//></span>` : null}
            ${inCart[p.id] ? html`<span class="incart">${inCart[p.id]}</span>` : null}
            <div class="info"><div class="name" title=${p.name}>${p.name}</div>
              <div class="price">${p.price_is_from ? html`<small>mulai </small>` : null}${rupiah(p.price)}</div></div>
          </button>`)}
        </div>
      </div>
      <aside class="cart-panel" aria-label="Keranjang">${cartPanel}</aside>
    </div>
    ${totals.count > 0 && !sheet ? html`<button class="cart-fab" onClick=${() => setSheet({ kind: 'cart' })}><span class="count">${totals.count}</span><span class="grow" style="text-align:left">Lihat keranjang</span><b>${rupiah(totals.total)}</b></button>` : null}

    ${sheet?.kind === 'cart' ? html`<${Sheet} title="Keranjang" onClose=${() => setSheet(null)}><div class="stack">${cartPanel}</div><//>` : null}
    ${sheet?.kind === 'product' ? html`<${ProductSheet} product=${sheet.product} menu=${menu} cart=${cart} initial=${sheet.edit} onClose=${() => setSheet(null)}
      onAdd=${(line) => { if (guard.tryDispatch(sheet.edit ? { type: 'replace', key: sheet.edit.key, line } : { type: 'add', line })) setSheet(null); }} />` : null}
    ${sheet?.kind === 'discount' ? html`<${DiscountSheet} discount=${discount} subtotal=${totals.subtotal} onClose=${() => setSheet({ kind: window.innerWidth < 900 ? 'cart' : null })} onDone=${(d) => { setDiscount(d.type === 'none' ? null : d); setSheet(window.innerWidth < 900 ? { kind: 'cart' } : null); }} />` : null}
    ${sheet?.kind === 'pay' ? html`<${PaymentSheet} order=${order} totals=${totals} onPaid=${finish} onStockError=${stockError} onClose=${() => setSheet(null)} />` : null}
    ${sheet?.kind === 'qris' ? html`<${QrisWaiting} txn=${sheet.txn} onPaid=${finish} onStockError=${(e) => { setSheet(null); toastError(e); loadPending(); }}
      onClose=${(r) => { setSheet(null); loadPending(); if (r?.cancelled) loadMenu(); }} />` : null}
    ${sheet?.kind === 'pending' ? html`<${PendingSheet} list=${pending} onOpen=${(t) => setSheet({ kind: 'qris', txn: t })} onClose=${() => setSheet(null)} />` : null}
    ${done ? html`<${DoneSheet} txn=${done} onClose=${() => setDone(null)} />` : null}
    ${guard.sheet}
    ${commonSheets}
  </div>`;
}

/** Same layout as the cashier screen (search, chips, product cards, cart) while the menu loads. */
function KasirSkeleton() {
  return html`<div class="kasir-body loading-fade" aria-label="Memuat menu">
    <div class="kasir-menu">
      <div class="kasir-tools"><div class="skeleton" style="height:48px" /><div class="row" style="gap:6px"><div class="skeleton" style="height:44px;flex:1;border-radius:12px" /></div></div>
      <div class="product-grid">${Array.from({ length: 12 }, () => html`<div class="pcard sk"><div class="ph skeleton" style="border-radius:0" /><div class="info"><div class="skeleton" style="height:37px;width:80%" /><div class="skeleton" style="height:19px;width:45%" /></div></div>`)}</div>
    </div>
    <aside class="cart-panel"><div class="cart-head"><h2>Keranjang</h2></div><div class="cart-lines"><div class="empty"><${Icon} name="cart" /><b>Memuat menu…</b></div></div></aside>
  </div>`;
}

function CartPanel({ cart, dispatch, menu, totals, discount, setDiscountSheet, mayDiscount, orderType, setOrderType, error, onEdit, onPay }) {
  const [clear, setClear] = useState(false);
  const fieldErr = error instanceof ApiError && error.status === 422 ? Object.values(error.fields || {})[0] : null;
  return html`<div style="display:flex;flex-direction:column;min-height:0;height:100%">
    <div class="cart-head"><h2><span class="in-sheet-hide">Keranjang </span><span class="subtle">${totals.count ? totals.count + ' item' : ''}</span></h2>
      ${cart.length ? html`<${Button} size="sm" kind="ghost" icon="trash" onClick=${() => setClear(true)}>Kosongkan<//>` : null}</div>
    <div class="cart-lines">
      ${error && error.code === 'insufficient_stock' ? html`<${ShortageBox} error=${error} />` : null}
      ${fieldErr ? html`<${Alert} kind="danger">${fieldErr} Perbaiki item lalu bayar lagi.<//>` : null}
      ${error && error.code !== 'insufficient_stock' && !fieldErr ? html`<${Alert} kind="danger">${error.message}<//>` : null}
      <${CartLines} cart=${cart} dispatch=${dispatch} menu=${menu} onEdit=${onEdit} />
    </div>
    <div class="cart-foot">
      <div class="order-type" role="radiogroup" aria-label="Jenis pesanan">
        ${ORDER_TYPES.map((o) => html`<button type="button" role="radio" aria-checked=${orderType === o.value} class=${orderType === o.value ? 'on' : ''} onClick=${() => setOrderType(o.value)}>${o.label}</button>`)}
      </div>
      <div class="tot"><span>Subtotal</span><span class="num">${rupiah(totals.subtotal)}</span></div>
      ${mayDiscount ? html`<div class="tot"><button class="btn btn-sm btn-ghost" style="padding:0" onClick=${setDiscountSheet} disabled=${!cart.length}><${Icon} name="tag" />${totals.discount ? 'Diskon' + (discount.type === 'percent' ? ' ' + discount.value + '%' : '') : 'Tambah diskon'}</button><span class="num">${totals.discount ? '−' + rupiah(totals.discount) : ''}</span></div>` : null}
      <div class="grand"><span>Total</span><b>${rupiah(totals.total)}</b></div>
      <${Button} kind="primary" class="btn-pay" block disabled=${!cart.length} onClick=${onPay}><${Icon} name="wallet" />Bayar<//>
    </div>
    ${clear ? html`<${ConfirmSheet} title="Kosongkan keranjang?" kind="danger" confirmLabel="Kosongkan" onClose=${() => setClear(false)} onConfirm=${async () => dispatch({ type: 'clear' })} />` : null}
  </div>`;
}

function OpenShiftPrompt({ onOpen, onShift }) {
  // Step 2 of opening the store: the server says whether clocking in is done. Asked again when the person comes back.
  const [opening, setOpening] = useState(null);
  const [err, setErr] = useState(null);
  const load = () => { setErr(null); api('shifts/current').then((r) => { if (r.shift) onShift(r.shift); else setOpening(r.opening); }).catch(setErr); };
  useEffect(() => {
    load();
    const back = () => { if (document.visibilityState === 'visible') load(); };
    document.addEventListener('visibilitychange', back);
    return () => document.removeEventListener('visibilitychange', back);
  }, []);
  if (err) return html`<div class="full-overlay"><div class="card card-pad"><${ErrorBox} error=${err} onRetry=${load} /></div></div>`;
  if (opening && !opening.allowed) {
    const url = session.config?.karyawan_url;
    return html`<div class="full-overlay"><div class="card card-pad stack" style="text-align:center">
      <img src=${LOGO} alt="" width="64" height="64" style="margin:0 auto;border-radius:22%" />
      <h2>Kasir belum bisa dibuka</h2>
      <p class="muted">${opening.message}</p>
      ${opening.code === 'attendance_required' && url ? html`<a class="btn btn-primary btn-pay" href=${url + '/#/'}>Absen masuk dulu</a>` : null}
      <${Button} icon="refresh" onClick=${load}>Cek lagi<//>
    </div></div>`;
  }
  return html`<div class="full-overlay"><div class="card card-pad stack" style="text-align:center">
    <img src=${LOGO} alt="" width="64" height="64" style="margin:0 auto;border-radius:22%" />
    <h2>Mulai shift kasir</h2>
    <p class="muted">Hitung uang tunai di laci, lalu masukkan sebagai modal awal.</p>
    <${Button} kind="primary" class="btn-pay" loading=${!opening} onClick=${onOpen}>Buka shift<//>
    ${can('catalog.manage') || can('reports.view') ? html`<a class="btn" href="#/bo">Ke Backoffice</a>` : null}
  </div></div>`;
}

function PendingSheet({ list, onOpen, onClose }) {
  return html`<${Sheet} title="QRIS menunggu pembayaran" onClose=${onClose}>
    ${list.length === 0 ? html`<${Empty} icon="qr" title="Tidak ada tagihan QRIS" />` : html`<ul class="list card">${list.map((t) => html`<li><button class="list-item" onClick=${() => onOpen(t)}>
      <div class="grow"><div class="title">${t.number}${t.order_type_label ? ' · ' + t.order_type_label : ''}</div><div class="meta">${timeOnly(t.created_at)} · ${t.cashier_name}</div></div>
      <div class="right"><b class="num">${rupiah(t.total)}</b><div>${t.status === 'expired' ? html`<${Badge} kind="danger">Waktu habis<//>` : html`<${Badge} kind="warning">Menunggu<//>`}</div></div>
    </button></li>`)}</ul>`}
  <//>`;
}

function HistorySheet({ onClose }) {
  const [list, setList] = useState(null);
  const [err, setErr] = useState(null);
  const today = todayLocal();
  const since = session.me.shift?.business_date || today; // an open shift keeps its own date after midnight
  const load = () => { setErr(null); return api('transactions', { query: { from: since < today ? since : today, to: today, mine: can('transactions.view_all') ? undefined : 1, per_page: 50 } }).then(setList).catch(setErr); };
  useEffect(() => { load(); }, []);
  const reprint = async (id) => {
    try {
      const t = await api('transactions/' + id);
      await printReceipt(t);
      await api(`transactions/${id}/printed`, { method: 'POST' });
    } catch (e) { toastError(e); }
  };
  return html`<${Sheet} title="Transaksi hari ini" onClose=${onClose}>
    ${err ? html`<${ErrorBox} error=${err} onRetry=${load} />` : !list ? html`<${Loading} />` : html`<div class="stack">
      <div class="between"><span class="muted">${list.total} transaksi</span><b class="num">${rupiah(list.sum)}</b></div>
      ${list.items.length === 0 ? html`<${Empty} icon="receipt" title="Belum ada transaksi hari ini" />` : html`<ul class="list card">${list.items.map((t) => html`<li class="list-item static">
        <div class="grow"><div class="title">${t.number} · ${timeOnly(t.created_at)}</div><div class="meta ellipsis">${t.items_text}</div>
          <div class="meta">${[t.order_type_label, methodName(t.payment_method, t), t.status_label].filter(Boolean).join(' · ')}</div></div>
        <div class="right"><span class="amount">${rupiah(t.total)}</span>
          ${t.status === 'paid' ? html`<${Button} size="sm" icon="printer" onClick=${() => reprint(t.id)}>Cetak<//>` : null}</div>
      </li>`)}</ul>`}
    </div>`}
  <//>`;
}

function StockSheet({ onClose }) {
  const [list, setList] = useState(null);
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('');
  const [err, setErr] = useState(null);
  const load = () => { setErr(null); return api('stock').then(setList).catch(setErr); };
  useEffect(() => { load(); }, []);
  const shown = (list || []).filter((s) => (!q || s.name.toLowerCase().includes(q.toLowerCase())) && (!status || s.status === status));
  return html`<${Sheet} title="Stok bahan (lihat saja)" onClose=${onClose}>
    <div class="stack">
      <${TouchText} label="Cari bahan" value=${q} onInput=${setQ} placeholder="Cari bahan…" maxLength=${40} />
      <${Chips} value=${status} onChange=${setStatus} options=${[{ value: '', label: 'Semua' }, { value: 'low', label: 'Menipis' }, { value: 'out', label: 'Habis' }, { value: 'safe', label: 'Tersedia' }]} />
      ${err ? html`<${ErrorBox} error=${err} onRetry=${load} />` : !list ? html`<${Loading} />` : shown.length === 0 ? html`<${Empty} icon="box" title="Tidak ada bahan" />` : html`<ul class="list card">${shown.map((s) => html`<li class="list-item static">
        <div class="grow"><div class="title">${s.name}</div><div class="meta">${s.category_name || '—'} · min <${Qty} value=${s.min_stock} unit=${s.unit} />${Number(s.reserved) > 0 ? html` · dipesan <${Qty} value=${s.reserved} unit=${s.unit} />` : null}</div></div>
        <div class="right"><span class="amount"><${Qty} value=${s.on_hand} unit=${s.unit} /></span><${StockBadge} status=${s.status} /></div>
      </li>`)}</ul>`}
    </div>
  <//>`;
}

function KasirMenu({ shift, onClose, onShift }) {
  const [vkb, setVkb] = useState(vkbEnabled());
  return html`<${Sheet} title="Menu kasir" onClose=${onClose}>
    <div class="stack">
      <div class="row"><div class="grow"><b>${session.me.user.name}</b><div class="subtle">${session.me.user.role.label}</div></div></div>
      ${shift ? html`<div class="card card-pad stack-sm">
        <div class="between"><b>Shift ${shift.number}</b><span class="subtle">sejak ${timeOnly(shift.opened_at)}</span></div>
        <${CashSummary} s=${shift} />
        <div class="btn-row"><${Button} icon="wallet" onClick=${() => onShift('cash-entry')}>Kas masuk / keluar<//><${Button} kind="danger" icon="lock" onClick=${() => onShift('close-shift')}>Tutup shift<//></div>
        ${shift.entries?.length ? html`<details><summary class="subtle" style="cursor:pointer;padding:6px 0">Riwayat kas shift ini (${shift.entries.length})</summary><${EntryList} entries=${shift.entries} /></details>` : null}
      </div>` : html`<${Button} kind="primary" size="lg" onClick=${() => onShift('open-shift')}>Buka shift<//>`}
      <label class="between" style="min-height:52px"><span><b>Keyboard layar</b><div class="subtle">Untuk layar sentuh tanpa keyboard fisik.</div></span>
        <span class="switch"><input type="checkbox" checked=${vkb} onChange=${(e) => { setVkb(e.currentTarget.checked); setVkbEnabled(e.currentTarget.checked); location.reload(); }} /><span /></span></label>
      ${can('catalog.manage') || can('reports.view') || can('transactions.manual') || can('settings.manage') ? html`<a class="btn btn-block" href="#/bo"><${Icon} name="grid" />Backoffice</a>` : null}
      ${shift ? null : html`<${OutletPicker} />`}
      <${PortalLinks} />
    </div>
  <//>`;
}

/**
 * Cash in/out of the drawer during the shift, outside sales. The cashier picks one of the categories
 * the Owner/Admin prepared in Backoffice (never types a new one), the amount, and an optional note.
 */
const ENTRY_TYPES = [
  { value: 'expense', label: 'Pengeluaran', kind: 'expense', hint: 'Uang tunai keluar dari laci, mis. biaya kurir.' },
  { value: 'cash_in', label: 'Pemasukan', kind: 'income', hint: 'Uang tunai masuk ke laci di luar penjualan, mis. tambahan modal.' },
  { value: 'deposit', label: 'Setoran', kind: null, hint: 'Uang tunai laci diserahkan ke Owner/bank.' },
];

function CashEntrySheet({ shift, onClose, onDone }) {
  const [f, setF, draft] = useDraft('kas-shift-' + shift.id, { type: 'expense', categoryId: null, amount: '', note: '' });
  const { type, categoryId, amount, note } = f;
  const setAmount = (v) => setF((x) => ({ ...x, amount: v }));
  const setNote = (v) => setF((x) => ({ ...x, note: v }));
  const setCategoryId = (v) => setF((x) => ({ ...x, categoryId: v }));
  const [cats, setCats] = useState(null);
  const [catErr, setCatErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [confirm, setConfirm] = useState(false);
  const loadCats = () => { setCatErr(null); api('cash-categories').then(setCats).catch(setCatErr); };
  useEffect(() => { loadCats(); }, []);
  const t = ENTRY_TYPES.find((x) => x.value === type);
  const options = (cats || []).filter((c) => c.kind === t.kind);
  const category = options.find((c) => c.id === categoryId) || null;
  const needsCategory = t.kind !== null;
  const ready = Number(amount) > 0 && (!needsCategory || !!category);
  const pick = (v) => { setF((x) => ({ ...x, type: v, categoryId: null })); setErr(null); };
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      const s = await api(`shifts/${shift.id}/entries`, { method: 'POST', body: { type, amount, category_id: needsCategory ? categoryId : undefined, note: note.trim() || undefined } });
      draft.clear();
      toast(t.label + ' ' + rupiah(amount) + ' tercatat.', 'success');
      onDone(s);
    } catch (e) {
      setErr(e);
      setBusy(false);
      setConfirm(false);
      if (e instanceof ApiError && e.fields?.category_id) loadCats();
    }
  };
  if (confirm) {
    return html`<${Sheet} title=${'Simpan ' + t.label.toLowerCase() + '?'} onClose=${() => !busy && setConfirm(false)} footer=${html`<${Button} onClick=${() => setConfirm(false)} disabled=${busy}>Kembali<//><${Button} kind="primary" loading=${busy} onClick=${save}>Ya, simpan<//>`}>
      <div class="stack">
        <dl class="kv" style="font-size:16px"><dt>Jenis</dt><dd>${t.label}</dd>${category ? html`<dt>Kategori</dt><dd>${category.name}</dd>` : null}<dt>Nominal</dt><dd><b>${rupiah(amount)}</b></dd>${note.trim() ? html`<dt>Catatan</dt><dd>${note.trim()}</dd>` : null}</dl>
        <p class="muted">${type === 'cash_in' ? 'Uang tunai di laci bertambah' : 'Uang tunai di laci berkurang'} ${rupiah(amount)}.</p>
      </div>
    <//>`;
  }
  return html`<${Sheet} title="Kas masuk / keluar" onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" disabled=${!ready} onClick=${() => setConfirm(true)}>Lanjut<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Segmented} value=${type} onChange=${pick} options=${ENTRY_TYPES} />
      <p class="subtle">${t.hint}</p>
      ${needsCategory ? html`<div><div class="label" style="margin-bottom:6px">Kategori ${t.label.toLowerCase()}</div>
        ${catErr ? html`<${ErrorBox} error=${catErr} onRetry=${loadCats} />` : !cats ? html`<div class="cat-grid">${[1, 2, 3].map(() => html`<div class="skeleton" style="height:52px" />`)}</div>`
          : options.length === 0 ? html`<${Alert} kind="warning">Belum ada kategori ${t.label.toLowerCase()} yang aktif. Minta Owner/Admin menambahkannya di Backoffice → Kategori Kas.<//>`
          : html`<div class="cat-grid" role="radiogroup" aria-label=${'Kategori ' + t.label}>${options.map((c) => html`<button type="button" role="radio" aria-checked=${categoryId === c.id} class=${'cat' + (categoryId === c.id ? ' on' : '')} onClick=${() => setCategoryId(c.id)}>${c.name}</button>`)}</div>`}
      </div>` : null}
      <div class="keypad-display"><small>Rp</small>${Number(amount || 0).toLocaleString('id-ID')}</div>
      <${KeypadInline} value=${amount} onChange=${setAmount} />
      <${TouchText} label="Catatan" value=${note} onInput=${setNote} placeholder="Catatan (opsional), mis. ongkir ke pelanggan" maxLength=${255} />
      ${type !== 'cash_in' && Number(amount) > Number(shift.expected_cash) ? html`<${Alert} kind="warning">Melebihi uang tunai yang seharusnya ada di laci (${rupiah(shift.expected_cash)}).<//>` : null}
      ${err ? html`<${Alert} kind="danger">${Object.values(err.fields || {})[0] || err.message}<//>` : null}
    </div>
  <//>`;
}

/** Saldo kas = modal awal + penjualan tunai − void tunai + pemasukan − pengeluaran − setoran; non-cash shown apart. */
function CashSummary({ s, big }) {
  return html`<div class="stack-sm">
    <dl class="kv" style=${big ? 'font-size:15px' : ''}>
      <dt>Modal awal</dt><dd>${rupiah(s.opening_cash)}</dd>
      <dt>Penjualan tunai</dt><dd>+${rupiah(s.cash_sales)}</dd>
      ${Number(s.cash_refunds) ? html`<dt>Void tunai</dt><dd>−${rupiah(s.cash_refunds)}</dd>` : null}
      <dt>Pemasukan tunai</dt><dd>+${rupiah(s.cash_in)}</dd>
      <dt>Pengeluaran tunai</dt><dd>−${rupiah(s.expenses)}</dd>
      <dt>Setoran tunai</dt><dd>−${rupiah(s.deposits)}</dd>
      <dt><b>Saldo kas (di laci)</b></dt><dd><b>${rupiah(s.expected_cash)}</b></dd>
    </dl>
    ${(s.by_method || []).some((m) => m.code !== 'cash') ? html`<dl class="kv"><dt class="section-title" style="grid-column:1/-1">Non-tunai (tidak masuk laci)</dt>
      ${s.by_method.filter((m) => m.code !== 'cash').map((m) => html`<dt>${m.name} <span class="subtle">(${m.count})</span></dt><dd>${rupiah(m.total)}</dd>`)}</dl>` : null}
  </div>`;
}

function EntryList({ entries }) {
  return html`<ul class="list">${entries.slice().reverse().map((e) => html`<li class="list-item static top" style="min-height:44px;padding-left:0;padding-right:0">
    <div class="grow"><div class="title">${e.label}${e.category ? ' · ' + e.category : ''}</div><div class="meta">${timeOnly(e.at)} · ${e.by}${e.note ? ' · ' + e.note : ''}</div></div>
    <b class=${'amount ' + (e.type === 'cash_in' ? 'plus' : 'minus')}>${e.type === 'cash_in' ? '+' : '−'}${rupiah(e.amount)}</b></li>`)}</ul>`;
}

function KeypadInline({ value, onChange }) {
  return html`<${Keypad} value=${value} onChange=${onChange} enterLabel="OK" max=${10} />`;
}

/** Before the closing hour there is only the notice: no cash figures, no form, no button. */
function CloseShiftSheet({ shift, onClose, onDone, onFresh }) {
  const [now, setNow] = useState(null);
  const [err, setErr] = useState(null);
  const load = () => { setErr(null); api('shifts/current').then((r) => { if (r.shift) onFresh(r.shift); setNow(r); }).catch(setErr); };
  useEffect(() => { load(); }, []);
  if (err) return html`<${Sheet} title="Tutup shift" onClose=${onClose}><${ErrorBox} error=${err} onRetry=${load} /><//>`;
  if (!now) return html`<${Sheet} title="Tutup shift" onClose=${onClose}><${Loading} rows="3" /><//>`;
  if (now.shift && now.shift.closing && !now.shift.closing.allowed) return html`<${Sheet} title="Tutup shift" onClose=${onClose} footer=${html`<${Button} kind="primary" onClick=${onClose}>Mengerti<//>`}>
    <${Empty} icon="clock" title="Belum waktunya tutup kasir">${now.shift.closing.message}<//><//>`;
  return html`<${CloseShiftForm} shift=${now.shift || shift} onClose=${onClose} onDone=${onDone} />`;
}

function CloseShiftForm({ shift, onClose, onDone }) {
  const [f, setF, draft] = useDraft('tutup-shift-' + shift.id, { counted: '', note: '' });
  const { counted, note } = f;
  const setCounted = (v) => setF((x) => ({ ...x, counted: v }));
  const setNote = (v) => setF((x) => ({ ...x, note: v }));
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [result, setResult] = useState(null);
  const diff = Number(counted || 0) - Number(shift.expected_cash);
  const close = async () => {
    setBusy(true);
    setErr(null);
    try { const r = await api(`shifts/${shift.id}/close`, { method: 'POST', body: { counted_cash: counted || '0', note } }); draft.clear(); setResult(r); } catch (e) { setErr(e); setBusy(false); }
  };
  if (result) {
    return html`<${Sheet} title=${'Shift ' + result.number + ' ditutup'} onClose=${onDone} footer=${html`<${Button} onClick=${onDone}>Selesai<//>${session.config?.karyawan_url && !can('shifts.view_all') ? html`<a class="btn btn-primary" href=${session.config.karyawan_url + '/#/'}><${Icon} name="arrowR" />Lanjut tutup toko</a>` : null}`}>
      <div class="stack">
        <${CashSummary} s=${result} big />
        <dl class="kv" style="font-size:15px">
          <dt><b>Uang fisik dihitung</b></dt><dd>${rupiah(result.counted_cash)}</dd>
          <dt><b>Selisih</b></dt><dd style=${'color:' + (Number(result.difference) === 0 ? 'var(--success)' : 'var(--danger)')}>${Number(result.difference) > 0 ? '+' : ''}${rupiah(result.difference)}</dd>
        </dl>
        ${result.entries_by_category?.length ? html`<section class="card card-pad"><div class="section-title">Kas masuk/keluar per kategori</div><dl class="kv">
          ${result.entries_by_category.map((c) => html`<dt>${c.label}${c.category ? ' · ' + c.category : ''} <span class="subtle">(${c.count})</span></dt><dd>${c.type === 'cash_in' ? '+' : '−'}${rupiah(c.total)}</dd>`)}</dl></section>` : null}
      </div>
    <//>`;
  }
  return html`<${Sheet} title="Tutup shift" onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="danger" loading=${busy} onClick=${close}>Tutup shift<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${CashSummary} s=${shift} />
      <p class="label">Hitung uang fisik di laci:</p>
      <div class="keypad-display"><small>Rp</small>${Number(counted || 0).toLocaleString('id-ID')}</div>
      ${counted !== '' ? html`<div class=${'change-box' + (diff === 0 ? '' : ' short')}><span>Selisih</span><b>${diff > 0 ? '+' : ''}${rupiah(diff)}</b></div>` : null}
      <${KeypadInline} value=${counted} onChange=${setCounted} />
      <${TouchText} label="Catatan" value=${note} onInput=${setNote} placeholder="Catatan (opsional)" maxLength=${500} />
      ${err ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

/** Opening the cashier needs clock-in first (Van Damik Karyawan). */
function OpsGateSheet({ error, onClose }) {
  const url = session.config?.karyawan_url;
  return html`<${Sheet} title="Belum bisa buka kasir" onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose}>Tutup<//>
      ${url ? html`<a class="btn btn-primary" href=${url + '/#/'}><${Icon} name="arrowR" />Buka aplikasi Karyawan</a>` : null}`}>
    <div class="stack">
      <${Alert} kind="warning">${error.message}<//>
      <p class="muted">Urutan buka toko: absen masuk, buka kasir, lalu laporan buka toko. Absen masuk dulu di aplikasi Karyawan, lalu kembali ke sini.</p>
    </div>
  <//>`;
}
