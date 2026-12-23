// Cart engine + product options + payment flow, shared by the cashier screen and manual transactions.
// Prices shown here are a preview; the server recalculates everything (prices, add-on rules, BOM, stock).
import { html, useState, useEffect, useMemo, useRef, api, rupiah, uid, toast, toastError, session, ApiError, parseUtc, useBackClose } from './lib.js';
import { Icon, Sheet, Button, Badge, Alert, Segmented, ConfirmSheet } from './ui.js';
import { Keypad, KeypadSheet, TouchText } from './keyboard.js';
import { printReceipt } from './print.js';

// ------------------------------------------------------------------ cart state

export function lineKey(l) {
  const addons = [...l.addons].sort((a, b) => a.addon_id - b.addon_id).map((a) => a.addon_id + 'x' + a.qty).join(',');
  return [l.product_id, l.variant_id || 0, addons, (l.note || '').trim()].join('|');
}

export function cartReducer(state, action) {
  switch (action.type) {
    case 'add': {
      const key = lineKey(action.line);
      const found = state.find((l) => l.key === key);
      if (found) return state.map((l) => (l.key === key ? { ...l, qty: Math.min(999, l.qty + action.line.qty) } : l));
      return [...state, { ...action.line, key }];
    }
    case 'replace': {
      const key = lineKey(action.line);
      const rest = state.filter((l) => l.key !== action.key);
      const dup = rest.find((l) => l.key === key);
      if (dup) return rest.map((l) => (l.key === key ? { ...l, qty: Math.min(999, l.qty + action.line.qty) } : l));
      return state.map((l) => (l.key === action.key ? { ...action.line, key } : l));
    }
    case 'qty':
      return state.map((l) => (l.key === action.key ? { ...l, qty: Math.max(1, Math.min(999, action.qty)) } : l));
    case 'remove':
      return state.filter((l) => l.key !== action.key);
    case 'clear':
      return [];
    case 'load':
      return action.lines;
    default:
      return state;
  }
}

/** Client-side price preview of one line from the menu data. */
export function linePrice(line, menu) {
  const p = menu.productById[line.product_id];
  if (!p) return { unit: 0, total: 0 };
  const v = p.variants.find((x) => x.id === line.variant_id);
  let unit = Number(v ? v.price : p.price || 0);
  for (const a of line.addons) unit += Number(menu.addonById[a.addon_id]?.price || 0) * a.qty;
  return { unit, total: unit * line.qty };
}

export function indexMenu(menu) {
  const groupById = Object.fromEntries(menu.groups.map((g) => [g.id, g]));
  const addonById = {};
  for (const g of menu.groups) for (const a of g.addons) addonById[a.id] = { ...a, group: g };
  return { ...menu, stock: menu.stock || {}, groupById, addonById, productById: Object.fromEntries(menu.products.map((p) => [p.id, p])) };
}

// ------------------------------------------------------------------ stock check of the whole cart
// Preview only (the server checks again when paying). Exact decimals: quantities are scaled
// integers (4 decimals), never floats, so 0,5 + 0,5 + 0,5 is exactly 1,5.

const Q = 10000n;
function units(v) {
  const s = String(v ?? '0');
  const neg = s.startsWith('-');
  const [i, f = ''] = s.replace('-', '').split('.');
  const b = BigInt(i || '0') * Q + BigInt((f + '0000').slice(0, 4));
  return neg ? -b : b;
}
function fromUnits(b) {
  const neg = b < 0n;
  const a = neg ? -b : b;
  const f = (a % Q).toString().padStart(4, '0').replace(/0+$/, '');
  return (neg ? '-' : '') + (a / Q).toString() + (f ? '.' + f : '');
}
export const fmtNum = (v) => String(v).replace('.', ',');

/** Ingredients one cart line needs: (variant or product BOM + add-on BOM × add-on qty) × line qty. */
export function lineNeeds(line, menu) {
  const need = new Map();
  const add = (id, q) => need.set(id, (need.get(id) || 0n) + q);
  const p = menu.productById[line.product_id];
  if (!p) return need;
  const base = p.has_variants ? p.variants.find((v) => v.id === line.variant_id)?.recipe : p.recipe;
  for (const r of base || []) add(r.item_id, units(r.qty));
  for (const a of line.addons || []) for (const r of menu.addonById[a.addon_id]?.recipe || []) add(r.item_id, units(r.qty) * BigInt(a.qty || 1));
  for (const [id, q] of need) need.set(id, q * BigInt(line.qty || 1));
  return need;
}

export function cartNeeds(cart, menu) {
  const total = new Map();
  for (const l of cart) for (const [id, q] of lineNeeds(l, menu)) total.set(id, (total.get(id) || 0n) + q);
  return total;
}

/**
 * Ingredients that would be short after `next` replaces `cart` — only those the change makes the cart
 * need MORE of (removing or lowering never blocks). Every short ingredient is listed, not just the first.
 */
export function blockingShortages(cart, next, menu) {
  const before = cartNeeds(cart, menu);
  const after = cartNeeds(next, menu);
  const out = [];
  for (const [id, q] of after) {
    const s = menu.stock[id];
    if (!s || q <= (before.get(id) || 0n)) continue;
    const avail = units(s.available);
    if (q > avail) out.push({ item_id: id, name: s.name, unit: s.unit, available: s.available, required: fromUnits(q), in_cart: fromUnits(before.get(id) || 0n) });
  }
  return out;
}

/** Status of every ingredient of `line` with the cart it would be added to (for the explanation sheet). */
export function ingredientRows(line, next, menu) {
  const all = cartNeeds(next, menu);
  return [...lineNeeds(line, menu).keys()].map((id) => {
    const s = menu.stock[id] || { name: 'Bahan #' + id, unit: '', available: '0' };
    const need = all.get(id) || 0n;
    const avail = units(s.available);
    return { item_id: id, name: s.name, unit: s.unit, available: s.available, required: fromUnits(need), ok: need <= avail, empty: avail <= 0n };
  }).sort((a, b) => Number(a.ok) - Number(b.ok) || a.name.localeCompare(b.name));
}

/** "Milo: stok tersedia 0 sachet, kebutuhan 2 sachet." */
export function shortText(s) {
  return `${s.name}: stok tersedia ${fmtNum(s.available)} ${s.unit}, kebutuhan ${fmtNum(s.required)} ${s.unit}.`;
}

/**
 * Explains why an item cannot be added: the item, the status of each of its ingredients and every
 * ingredient that is short. Written for cashiers: no codes, plain words, what to do next.
 */
export function StockShortSheet({ item, rows, shortages, onClose }) {
  const short = shortages || rows.filter((r) => !r.ok);
  const shared = short.some((s) => s.in_cart && s.in_cart !== '0');
  return html`<${Sheet} title="Stok bahan tidak mencukupi" onClose=${onClose} footer=${html`<${Button} kind="primary" block onClick=${onClose}>Mengerti<//>`}>
    <div class="stack">
      <div class="short-item"><span class="subtle">Item</span><b>${item}</b></div>
      ${rows && rows.length ? html`<section class="card"><div class="card-head"><h3>Bahan baku</h3></div>
        <ul class="list">${rows.map((r) => html`<li class="list-item static short-row">
          <span class="grow wrap-anywhere">${r.name}</span>
          ${r.ok ? html`<${Badge} kind="success">Tersedia<//>` : r.empty ? html`<${Badge} kind="danger">Habis<//>` : html`<${Badge} kind="warning">Kurang<//>`}
        </li>`)}</ul></section>` : null}
      <div class="shortage" role="alert">
        <div class="row" style="gap:8px"><${Icon} name="alert" /><span>Stok bahan tidak mencukupi</span></div>
        <ul>${short.map((s) => html`<li>${shortText(s)}</li>`)}</ul>
      </div>
      ${shared ? html`<p class="subtle">Kebutuhan dihitung dari seluruh isi keranjang (termasuk jumlah yang sudah ada).</p>` : null}
      <p class="muted">Kurangi jumlah, pilih variasi atau menu lain, atau minta Admin memperbarui stok di aplikasi Inventory (Stok Opname).</p>
    </div>
  <//>`;
}

/**
 * Cart changes that need MORE stock go through this guard: if any ingredient would be short, the change
 * is not applied and the explanation sheet opens instead. Removing and lowering always pass.
 */
export function useCartGuard(cart, dispatch, menu) {
  const [short, setShort] = useState(null);
  const tryDispatch = (action) => {
    if (menu && ['add', 'replace', 'qty', 'load'].includes(action.type)) {
      const next = cartReducer(cart, action);
      const list = blockingShortages(cart, next, menu);
      if (list.length) {
        const line = action.line || cart.find((l) => l.key === action.key);
        const lbl = line ? lineLabel(line, menu) : { name: 'Item' };
        setShort({ item: lbl.name + (lbl.variant ? ' — ' + lbl.variant : ''), rows: line ? ingredientRows({ ...line, qty: 1 }, next, menu) : [], shortages: list });
        return false;
      }
    }
    dispatch(action);
    return true;
  };
  const sheet = short ? html`<${StockShortSheet} ...${short} onClose=${() => setShort(null)} />` : null;
  return { tryDispatch, sheet, explain: setShort };
}

/** Explanation for a product/variant that the menu already marks as out of stock (server data). */
export function soldOutInfo(product, menu) {
  if (product.sold_out_reason === 'manual') return null;
  const one = { product_id: product.id, variant_id: null, qty: 1, addons: [], note: '' };
  const rows = product.has_variants ? [] : ingredientRows(one, [one], menu);
  return { item: product.name, rows, shortages: product.short?.length ? product.short : rows.filter((r) => !r.ok) };
}

export function cartTotals(cart, menu, discount) {
  const subtotal = cart.reduce((s, l) => s + linePrice(l, menu).total, 0);
  let disc = 0;
  if (discount?.type === 'amount') disc = Math.min(subtotal, Number(discount.value || 0));
  if (discount?.type === 'percent') disc = Math.round((subtotal * Math.min(100, Number(discount.value || 0))) / 100);
  return { subtotal, discount: disc, total: subtotal - disc, count: cart.reduce((s, l) => s + l.qty, 0) };
}

// ------------------------------------------------------------------ product options sheet

/**
 * Choose variant, add-ons and quantity. Validates group rules and the stock of the whole cart
 * before adding (the server checks both again when paying).
 */
export function ProductSheet({ product, menu, initial, cart = [], onAdd, onClose }) {
  const groups = product.group_ids.map((id) => menu.groupById[id]).filter((g) => g && g.addons.length);
  const [variantId, setVariantId] = useState(initial?.variant_id ?? (product.variants.filter((v) => v.available).length === 1 ? product.variants.find((v) => v.available).id : null));
  const [addons, setAddons] = useState(() => Object.fromEntries((initial?.addons || []).map((a) => [a.addon_id, a.qty])));
  const [qty, setQty] = useState(initial?.qty || 1);
  const [note, setNote] = useState(initial?.note || '');
  const [showNote, setShowNote] = useState(!!initial?.note);
  const [keypad, setKeypad] = useState(false);
  const [tried, setTried] = useState(false);

  const countIn = (g) => g.addons.filter((a) => addons[a.id]).length;
  const minOf = (g) => Math.max(g.min_select, g.is_required ? 1 : 0);
  const maxOf = (g) => (g.selection === 'single' ? 1 : g.max_select);
  const problems = [];
  if (product.has_variants && !variantId) problems.push('Pilih variasi.');
  for (const g of groups) {
    const n = countIn(g);
    if (n < minOf(g)) problems.push(`Pilih ${minOf(g) === 1 ? '1' : 'minimal ' + minOf(g)} di "${g.name}".`);
    if (maxOf(g) > 0 && n > maxOf(g)) problems.push(`Maksimal ${maxOf(g)} di "${g.name}".`);
  }

  const toggle = (g, a) => {
    setAddons((cur) => {
      const next = { ...cur };
      if (g.selection === 'single') {
        for (const x of g.addons) delete next[x.id];
        if (!cur[a.id]) next[a.id] = 1;
        return next;
      }
      if (next[a.id]) delete next[a.id];
      else if (!(maxOf(g) > 0 && countIn(g) >= maxOf(g))) next[a.id] = 1;
      return next;
    });
  };
  const addonQty = (a, d) => setAddons((cur) => ({ ...cur, [a.id]: Math.max(1, Math.min(a.max_qty, (cur[a.id] || 1) + d)) }));

  const line = {
    product_id: product.id,
    variant_id: product.has_variants ? variantId : null,
    qty,
    note: note.trim(),
    addons: Object.entries(addons).map(([id, q]) => ({ addon_id: Number(id), qty: q })),
  };
  const price = linePrice(line, menu);
  // Stock of the whole cart after this change (the edited line is replaced, not added twice).
  const next = cartReducer(cart, initial?.key ? { type: 'replace', key: initial.key, line } : { type: 'add', line });
  const shortages = product.has_variants && !variantId ? [] : blockingShortages(cart, next, menu);

  const submit = () => {
    setTried(true);
    if (problems.length || shortages.length) return;
    onAdd(line);
  };

  return html`<${Sheet} title=${product.name} onClose=${onClose} wide footer=${html`
      <div class="stepper" aria-label="Jumlah">
        <button type="button" aria-label="Kurangi" disabled=${qty <= 1} onClick=${() => setQty(qty - 1)}><${Icon} name="minus" /></button>
        <span class="val" role="button" tabindex="0" onClick=${() => setKeypad(true)}>${qty}</span>
        <button type="button" aria-label="Tambah" onClick=${() => setQty(Math.min(999, qty + 1))}><${Icon} name="plus" /></button>
      </div>
      <${Button} kind="primary" size="lg" onClick=${submit} disabled=${shortages.length > 0} style="flex:1">${initial ? 'Simpan' : 'Tambahkan'} · ${rupiah(price.total)}<//>`}>
    <div class="stack-lg">
      ${product.has_variants ? html`<section>
        <div class="group-head"><b>Pilih variasi</b><span class="req">Wajib</span></div>
        <div class="opt-grid">
          ${product.variants.map((v) => html`<button type="button" class=${'opt-tile' + (variantId === v.id ? ' on' : '')} disabled=${!v.available} onClick=${() => setVariantId(v.id)} aria-pressed=${variantId === v.id}>
            <b>${v.name}</b><span>${rupiah(v.price)}${!v.available ? ' · Habis' : v.portions !== null && v.portions <= 5 ? ` · sisa ${v.portions}` : ''}</span>
            ${!v.available && v.short?.length ? html`<small class="why">Kurang: ${v.short.map((s) => s.name).join(', ')}</small>` : null}
          </button>`)}
        </div>
      </section>` : null}

      ${groups.map((g) => html`<section>
        <div class="group-head"><b>${g.name}</b><span class=${minOf(g) > 0 ? 'req' : ''}>${g.rule}</span></div>
        <div class="opt-grid">
          ${g.addons.map((a) => {
            const on = !!addons[a.id];
            const full = !on && g.selection !== 'single' && maxOf(g) > 0 && countIn(g) >= maxOf(g);
            return html`<div class=${'opt-tile' + (on ? ' on' : '')} style=${!a.available || full ? 'opacity:.45' : ''}>
              <button type="button" style="all:unset;cursor:pointer;display:flex;flex-direction:column;gap:2px" disabled=${!a.available || full} onClick=${() => toggle(g, a)} aria-pressed=${on}>
                <b>${a.name}</b><span>${Number(a.price) ? '+ ' + rupiah(a.price) : 'Gratis'}${!a.available ? ' · Habis' : ''}</span>
                ${!a.available && a.short?.length ? html`<small class="why">Kurang: ${a.short.map((s) => s.name).join(', ')}</small>` : null}
              </button>
              ${on && a.max_qty > 1 ? html`<div class="addon-qty">
                <div class="stepper"><button type="button" aria-label=${'Kurangi ' + a.name} onClick=${() => addonQty(a, -1)} disabled=${addons[a.id] <= 1}><${Icon} name="minus" /></button>
                <span class="val">${addons[a.id]}×</span>
                <button type="button" aria-label=${'Tambah ' + a.name} onClick=${() => addonQty(a, 1)} disabled=${addons[a.id] >= a.max_qty}><${Icon} name="plus" /></button></div>
              </div>` : null}
            </div>`;
          })}
        </div>
      </section>`)}

      ${showNote ? html`<section>
        <div class="group-head"><b>Catatan item</b><span>opsional</span></div>
        <${TouchText} label="Catatan item" value=${note} onInput=${setNote} placeholder="Mis. tidak pedas, dipotong 4" maxLength=${255} />
      </section>` : html`<div><button type="button" class="btn btn-sm btn-ghost" onClick=${() => setShowNote(true)}><${Icon} name="plus" />Catatan item</button></div>`}
      ${tried && problems.length ? html`<${Alert} kind="danger">${problems.join(' ')}<//>` : null}
      ${shortages.length ? html`<div class="shortage" role="alert">
        <div class="row" style="gap:8px"><${Icon} name="alert" /><span>Stok bahan tidak mencukupi${qty > 1 ? ' untuk ' + qty + ' porsi' : ''}</span></div>
        <ul>${shortages.map((s) => html`<li>${shortText(s)}</li>`)}</ul>
        ${shortages.some((s) => s.in_cart !== '0') ? html`<div class="subtle" style="margin-top:4px;font-weight:600">Kebutuhan dihitung dari seluruh isi keranjang yang memakai bahan yang sama.</div>` : null}
      </div>` : null}
    </div>
    ${keypad ? html`<${KeypadSheet} title="Jumlah" initial=${String(qty)} onClose=${() => setKeypad(false)} validate=${(v) => (Number(v) >= 1 && Number(v) <= 999 ? null : 'Jumlah 1–999.')} onDone=${(v) => { setQty(Number(v)); setKeypad(false); }} />` : null}
  <//>`;
}

// ------------------------------------------------------------------ cart lines

export function lineLabel(line, menu) {
  const p = menu.productById[line.product_id];
  const v = p?.variants.find((x) => x.id === line.variant_id);
  return { name: p?.name || 'Produk', variant: v?.name || null, addons: line.addons.map((a) => (menu.addonById[a.addon_id]?.name || 'Add-on') + (a.qty > 1 ? ' ×' + a.qty : '')) };
}

/** dispatch may be the stock guard (useCartGuard().tryDispatch): "+" and a bigger quantity are checked against the stock. */
export function CartLines({ cart, dispatch, menu, onEdit, badKeys = [] }) {
  const [keypadFor, setKeypadFor] = useState(null);
  if (cart.length === 0) {
    return html`<div class="empty"><${Icon} name="cart" /><b>Keranjang kosong</b>Ketuk produk untuk menambahkan.</div>`;
  }
  return html`<div>
    ${cart.map((l) => {
      const lbl = lineLabel(l, menu);
      const price = linePrice(l, menu);
      return html`<div class=${'cart-line' + (badKeys.includes(l.key) ? ' bad' : '')} key=${l.key}>
        <div class="top">
          <div class="nm">${lbl.name}${lbl.variant ? html` — <span style="color:var(--brand-800)">${lbl.variant}</span>` : null}</div>
          <b class="num">${rupiah(price.total)}</b>
        </div>
        ${lbl.addons.length || l.note ? html`<div class="opt">${lbl.addons.length ? html`<div>+ ${lbl.addons.join(', ')}</div>` : null}${l.note ? html`<div>Catatan: <b>${l.note}</b></div>` : null}</div>` : null}
        <div class="bottom">
          <div class="stepper">
            <button type="button" aria-label="Kurangi" onClick=${() => (l.qty <= 1 ? dispatch({ type: 'remove', key: l.key }) : dispatch({ type: 'qty', key: l.key, qty: l.qty - 1 }))}><${Icon} name=${l.qty <= 1 ? 'trash' : 'minus'} /></button>
            <span class="val" role="button" tabindex="0" aria-label="Ubah jumlah" onClick=${() => setKeypadFor(l)}>${l.qty}</span>
            <button type="button" aria-label="Tambah" onClick=${() => dispatch({ type: 'qty', key: l.key, qty: l.qty + 1 })}><${Icon} name="plus" /></button>
          </div>
          <span class="subtle num grow" style="white-space:nowrap">${l.qty > 1 ? '@' + rupiah(price.unit) : ''}</span>
          ${onEdit ? html`<${Button} size="sm" kind="ghost" icon="edit" aria-label="Ubah pilihan" onClick=${() => onEdit(l)} />` : null}
          <${Button} size="sm" kind="ghost" icon="x" aria-label="Hapus" onClick=${() => dispatch({ type: 'remove', key: l.key })} />
        </div>
      </div>`;
    })}
    ${keypadFor ? html`<${KeypadSheet} title="Jumlah" initial=${String(keypadFor.qty)} onClose=${() => setKeypadFor(null)}
      validate=${(v) => (Number(v) >= 1 && Number(v) <= 999 ? null : 'Jumlah 1–999.')}
      onDone=${(v) => { dispatch({ type: 'qty', key: keypadFor.key, qty: Number(v) }); setKeypadFor(null); }} />` : null}
  </div>`;
}

/** Insufficient stock when paying: list EVERY short raw material. The cart is never cleared. */
export function ShortageBox({ error }) {
  if (!error) return null;
  const list = error.details?.shortages || [];
  return html`<div class="shortage" role="alert">
    <div class="row" style="gap:8px"><${Icon} name="alert" /><span>Stok bahan tidak mencukupi</span></div>
    ${list.length ? html`<ul>${list.map((s) => html`<li>${shortText(s)}${Number(s.reserved) > 0 ? ` (${fmtNum(s.reserved)} ${s.unit} sedang ditahan tagihan QRIS)` : ''}</li>`)}</ul>` : html`<div>${error.message}</div>`}
    <div style="margin-top:6px;font-weight:600">Kurangi jumlah atau hapus item, lalu bayar lagi.</div>
  </div>`;
}

export function DiscountSheet({ discount, subtotal, onDone, onClose }) {
  const [type, setType] = useState(discount?.type && discount.type !== 'none' ? discount.type : 'amount');
  const [v, setV] = useState(discount?.value ? String(discount.value) : '');
  const amount = type === 'percent' ? Math.round((subtotal * Math.min(100, Number(v || 0))) / 100) : Math.min(subtotal, Number(v || 0));
  const bad = type === 'percent' ? Number(v) > 100 : Number(v) > subtotal;
  return html`<${Sheet} title="Diskon" onClose=${onClose} footer=${html`
      <${Button} onClick=${() => onDone({ type: 'none', value: '' })}>Hapus diskon<//>
      <${Button} kind="primary" disabled=${!Number(v) || bad} onClick=${() => onDone({ type, value: v })}>Terapkan<//>`}>
    <div class="stack">
      <${Segmented} value=${type} onChange=${(t) => { setType(t); setV(''); }} options=${[{ value: 'amount', label: 'Nominal (Rp)' }, { value: 'percent', label: 'Persen (%)' }]} />
      <div class="keypad-display">${type === 'amount' ? html`<small>Rp</small>${Number(v || 0).toLocaleString('id-ID')}` : html`${v || 0}<small style="margin:0 0 0 6px">%</small>`}</div>
      <p class=${bad ? 'error' : 'muted'} style=${bad ? 'color:var(--danger);font-weight:700' : ''}>${bad ? 'Diskon melebihi batas.' : 'Potongan: ' + rupiah(amount)}</p>
      <${Keypad} value=${v} onChange=${setV} decimal=${type === 'percent'} max=${type === 'percent' ? 5 : 10} onEnter=${() => !bad && Number(v) && onDone({ type, value: v })} enterLabel="OK" />
    </div>
  <//>`;
}

// ------------------------------------------------------------------ payment

function suggestions(total, quick) {
  const out = new Set([total]);
  for (const step of [5000, 10000, 20000, 50000, 100000]) out.add(Math.ceil(total / step) * step);
  for (const q of quick || []) if (q >= total) out.add(q);
  return [...out].filter((x) => x >= total).sort((a, b) => a - b).slice(0, 6);
}

export const ORDER_TYPES = [
  { value: 'dine_in', label: 'Dine In' },
  { value: 'take_away', label: 'Take Away' },
  { value: 'online', label: 'Online Order' },
];
export const orderTypeLabel = (v) => ORDER_TYPES.find((o) => o.value === v)?.label || null;

/** Display name of a payment method code (also for methods that were removed later). */
export function methodName(code, t) {
  if (t?.payment_method_name) return t.payment_method_name;
  const m = (session.me.payment_methods || []).find((x) => x.code === code);
  return m ? m.name : code === 'cash' ? 'Tunai' : code === 'qris' ? 'QRIS' : code;
}

/**
 * Payment flow: choose one of the ACTIVE methods (Tunai, QRIS, and every method the Owner added) →
 *  Tunai  keypad + change;
 *  QRIS   official static image + amount, the cashier confirms after checking the merchant app;
 *  other  (Transfer, Debit, …) the cashier checks the payment, then confirms — final at once.
 * Calls onPaid(transaction) when the sale is final, onStockError(err) on insufficient stock.
 */
export function PaymentSheet({ order, totals, onPaid, onStockError, onClose, channel = 'pos', allowQrisPaid = false, qrisPaidLocked = false, resume }) {
  const methods = (session.me.payment_methods || []).filter((m) => m.is_active);
  const [method, setMethod] = useState(resume ? 'qris' : methods[0]?.code || 'cash');
  const [tendered, setTendered] = useState(channel === 'manual' ? String(totals.total) : '');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [pending, setPending] = useState(resume || null); // QRIS transaction waiting for payment
  const [qrisPaid, setQrisPaid] = useState(qrisPaidLocked); // a manual sale of an earlier day is always paid
  const [key] = useState(uid());
  const total = pending ? Number(pending.total) : totals.total;
  const paidNum = Number(tendered || 0);
  const change = paidNum - total;
  const current = methods.find((m) => m.code === method) || { code: method, kind: method === 'cash' ? 'cash' : method === 'qris' ? 'qris' : 'other', name: methodName(method) };

  const submit = async () => {
    setBusy(true);
    setErr(null);
    try {
      const t = await api('transactions', { method: 'POST', body: { ...order, idempotency_key: key, channel, payment: { method, amount_tendered: current.kind === 'cash' ? tendered : undefined, paid: current.kind === 'qris' && allowQrisPaid ? qrisPaid : undefined } } });
      if (t.status === 'paid') onPaid(t);
      else setPending(t);
    } catch (e) {
      setBusy(false);
      if (e instanceof ApiError && e.code === 'insufficient_stock') { onStockError(e); return; }
      if (e instanceof ApiError && e.status === 422 && e.fields?.items === undefined && Object.keys(e.fields || {}).some((k) => k.startsWith('items.'))) { onStockError(e); return; }
      if (e instanceof ApiError && e.status === 422 && (e.fields?.transaction_date || e.fields?.transaction_time)) { onStockError(e); return; }
      setErr(e);
    }
  };

  if (pending) return html`<${QrisWaiting} txn=${pending} onPaid=${onPaid} onStockError=${onStockError} onClose=${onClose} />`;
  if (!methods.length) return html`<${Sheet} title="Pembayaran" onClose=${onClose}><${Alert} kind="warning">Belum ada metode pembayaran yang aktif. Owner dapat mengaktifkannya di Backoffice → Pengaturan → Pembayaran.<//><//>`;

  return html`<${Sheet} title="Pembayaran" onClose=${busy ? undefined : onClose} wide>
    <div class="stack">
      <div class="pay-amount"><div class="lbl">Total yang harus dibayar</div><div class="val">${rupiah(total)}</div></div>
      ${methods.length > 1 ? html`<div class="method-grid" role="radiogroup" aria-label="Metode pembayaran">
        ${methods.map((m) => html`<button type="button" role="radio" aria-checked=${method === m.code} class=${'method' + (method === m.code ? ' on' : '')} onClick=${() => { setMethod(m.code); setErr(null); }}>
          <${Icon} name=${m.kind === 'cash' ? 'cash' : m.kind === 'qris' ? 'qr' : 'wallet'} />${m.name}</button>`)}
      </div>` : null}
      ${current.kind === 'cash' ? html`<div class="pay-split">
        <div class="stack">
          <div class="keypad-display"><small>Diterima Rp</small>${paidNum.toLocaleString('id-ID')}</div>
          <div class=${'change-box' + (change < 0 ? ' short' : '')}><span>${change < 0 ? 'Kurang' : 'Kembalian'}</span><b>${rupiah(Math.abs(change))}</b></div>
          <div class="quick">${suggestions(total, session.me.settings.quick_cash_amounts).map((a, i) => html`<button type="button" class=${i === 0 ? 'exact' : ''} onClick=${() => setTendered(String(a))}>${i === 0 ? 'Uang pas' : rupiah(a)}</button>`)}</div>
        </div>
        <div class="stack">
          <${Keypad} value=${tendered} onChange=${setTendered} onEnter=${() => change >= 0 && !busy && submit()} enterLabel="Bayar" max=${10} />
        </div>
      </div>
      <${Button} kind="primary" class="btn-pay" block loading=${busy} disabled=${change < 0 || !paidNum} onClick=${submit}><${Icon} name="check" />Bayar Tunai<//>`
      : current.kind === 'qris' ? html`<div class="stack">
        <p class="muted">Pelanggan memindai QRIS dan memasukkan <b>${rupiah(total)}</b>. Cek dana masuk di aplikasi merchant sebelum menekan "Sudah dibayar".</p>
        ${allowQrisPaid ? html`<label class="check"><input type="checkbox" checked=${qrisPaid} disabled=${qrisPaidLocked} onChange=${(e) => setQrisPaid(e.currentTarget.checked)} />Dana sudah masuk (langsung lunas)${qrisPaidLocked ? ' — transaksi tanggal lalu' : ''}</label>` : null}
        <${Button} kind="primary" class="btn-pay" block loading=${busy} onClick=${submit}><${Icon} name="qr" />${allowQrisPaid && qrisPaid ? 'Simpan sebagai Lunas' : 'Tampilkan QRIS'}<//>
      </div>`
      : html`<div class="stack">
        ${current.instructions ? html`<div class="card card-pad" style="white-space:pre-wrap;overflow-wrap:anywhere">${current.instructions}</div>` : null}
        <p class="muted">Pastikan pembayaran <b>${current.name}</b> sebesar <b>${rupiah(total)}</b> sudah diterima.</p>
        <${Button} kind="primary" class="btn-pay" block loading=${busy} onClick=${submit}><${Icon} name="check" />Sudah dibayar · ${current.name}<//>
      </div>`}
      ${err ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

/** Shows the official QRIS with the amount and waits for the cashier's confirmation. */
export function QrisWaiting({ txn, onPaid, onStockError, onClose }) {
  const [now, setNow] = useState(Date.now());
  const [busy, setBusy] = useState('');
  const [confirm, setConfirm] = useState(null);
  const [err, setErr] = useState(null);
  useEffect(() => {
    const t = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(t);
  }, []);
  const expires = parseUtc(txn.reservation_expires_at)?.getTime() || 0;
  const left = Math.max(0, Math.floor((expires - now) / 1000));
  const expired = txn.status === 'expired' || left === 0;

  const doConfirm = async () => {
    setBusy('confirm');
    try { onPaid(await api(`transactions/${txn.id}/confirm-payment`, { method: 'POST' })); } catch (e) {
      setBusy('');
      if (e instanceof ApiError && e.code === 'insufficient_stock') onStockError(e);
      else setErr(e);
    }
  };
  const doCancel = async (reason) => {
    await api(`transactions/${txn.id}/cancel`, { method: 'POST', body: { reason } });
    toast('Tagihan QRIS dibatalkan. Stok yang ditahan sudah dilepas.', 'success');
    onClose({ cancelled: true });
  };

  return html`<${Sheet} title=${'QRIS · ' + txn.number} onClose=${() => onClose({ keep: true })}>
    <div class="qris-box">
      ${err ? html`<${Alert} kind="danger">${err.message}<//>` : null}
      <div class="subtle">Tagihan QRIS yang belum selesai</div>
      <div class="amount">${rupiah(txn.total)}</div>
      <p class="muted" style="max-width:420px">Cek di aplikasi merchant apakah dananya sudah masuk. Kalau belum, batalkan tagihan ini dan pakai metode lain.</p>
      <div class=${expired ? 'badge badge-danger' : 'badge badge-warning'}>
        ${expired ? 'Waktu tahan stok habis — konfirmasi tetap bisa jika stok masih cukup' : html`Stok ditahan <span class="countdown">${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}</span>`}
      </div>
      <div class="stack" style="width:100%">
        <${Button} kind="success" class="btn-pay" block loading=${busy === 'confirm'} onClick=${() => setConfirm('pay')}><${Icon} name="check" />Sudah dibayar<//>
        <div class="btn-row">
          <${Button} kind="danger" icon="x" onClick=${() => setConfirm('cancel')}>Batalkan tagihan<//>
        </div>
        <p class="subtle">Tutup jendela ini untuk melayani pelanggan lain; tagihan tetap ada di tombol "QRIS menunggu".</p>
      </div>
    </div>
    ${confirm === 'pay' ? html`<${ConfirmSheet} title="Dana sudah masuk?" kind="success" confirmLabel="Ya, sudah masuk" onClose=${() => setConfirm(null)}
      message=${'Pastikan dana ' + rupiah(txn.total) + ' sudah tercatat di aplikasi merchant QRIS. Memindai QR saja bukan bukti pembayaran.'}
      onConfirm=${doConfirm} />` : null}
    ${confirm === 'cancel' ? html`<${ConfirmSheet} title="Batalkan tagihan QRIS?" kind="danger" confirmLabel="Batalkan" reason reasonLabel="Alasan" onClose=${() => setConfirm(null)} onConfirm=${doCancel} />` : null}
  <//>`;
}

/** After a successful sale: change, print, next customer. */
export function DoneSheet({ txn, onClose }) {
  const settings = session.me.settings;
  const printedOnce = useRef(false);
  const print = async () => {
    try {
      await printReceipt(txn, settings);
      const r = await api(`transactions/${txn.id}/printed`, { method: 'POST' });
      txn.print_count = r.print_count;
    } catch (e) { toastError(e); }
  };
  useEffect(() => {
    if (settings.auto_print && !printedOnce.current) { printedOnce.current = true; print(); }
  }, []);
  useBackClose(() => { onClose(); return true; });
  return html`<div class="full-overlay"><div class="card card-pad stack" role="dialog" aria-label="Transaksi berhasil">
    <div class="success-mark"><${Icon} name="check" /></div>
    <div class="c" style="text-align:center"><h2>Pembayaran berhasil</h2><p class="muted">${txn.number} · ${methodName(txn.payment_method, txn)}${txn.order_type_label ? ' · ' + txn.order_type_label : ''}</p></div>
    <dl class="kv" style="font-size:16px">
      <dt>Total</dt><dd class="num">${rupiah(txn.total)}</dd>
      ${txn.payment_method === 'cash' ? html`<dt>Diterima</dt><dd class="num">${rupiah(txn.amount_tendered)}</dd><dt><b>Kembalian</b></dt><dd class="num" style="font-size:24px;color:var(--success)">${rupiah(txn.change_amount)}</dd>` : null}
    </dl>
    <${Button} size="lg" icon="printer" onClick=${print}>Cetak struk<//>
    <${Button} kind="primary" class="btn-pay" onClick=${onClose}>Transaksi baru<//>
  </div></div>`;
}
