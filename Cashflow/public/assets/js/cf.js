// Cashflow building blocks shared by the pages: periods, money, ledger rows, record & detail sheets.
import { html, useState, useEffect, useRef, useApi, api, uid, rupiah, dateTime, dateOnly, todayLocal, addDays, toast, can, session, allOutlets, errorFields, ApiError } from './lib.js';
import { Icon, Button, Field, Input, MoneyInput, Select, Textarea, Sheet, ConfirmSheet, ErrorBox, Alert, Badge, Loading, outletLabel, ChooseOutlet } from './ui.js';
import { useDraft, DraftNote } from './kit.js';

// ------------------------------------------------------------------ periods

export const PERIODS = [
  ['today', 'Hari ini'],
  ['yesterday', 'Kemarin'],
  ['7d', '7 hari terakhir'],
  ['month', 'Bulan ini'],
  ['last_month', 'Bulan lalu'],
  ['custom', 'Pilih tanggal…'],
];

/** { preset, from, to } from the page query (?p=7d or ?p=custom&from=…&to=…). */
export function resolvePeriod(query = {}) {
  const t = todayLocal();
  const p = PERIODS.some(([k]) => k === query.p) ? query.p : 'today';
  const first = t.slice(0, 8) + '01';
  switch (p) {
    case 'yesterday': return { preset: p, from: addDays(t, -1), to: addDays(t, -1) };
    case '7d': return { preset: p, from: addDays(t, -6), to: t };
    case 'month': return { preset: p, from: first, to: t };
    case 'last_month': {
      const end = addDays(first, -1);
      return { preset: p, from: end.slice(0, 8) + '01', to: end };
    }
    case 'custom': {
      const ok = (d) => /^\d{4}-\d{2}-\d{2}$/.test(d || '');
      const from = ok(query.from) ? query.from : t;
      const to = ok(query.to) ? query.to : from;
      return from <= to ? { preset: p, from, to } : { preset: p, from: to, to: from };
    }
    default: return { preset: 'today', from: t, to: t };
  }
}

export function periodText({ from, to }) {
  return from === to ? dateOnly(from) : `${dateOnly(from)} – ${dateOnly(to)}`;
}

/** Dropdown with presets; "Pilih tanggal…" shows two date fields. Changes go into the URL. */
export function PeriodFilter({ period, onChange }) {
  const t = todayLocal();
  return html`<div class="period">
    <${Select} aria-label="Periode" value=${period.preset} options=${PERIODS.map(([value, label]) => ({ value, label }))}
      onChange=${(p) => onChange(p === 'custom' ? { p, from: period.from, to: period.to } : { p })} />
    ${period.preset === 'custom' ? html`<div class="dates">
      <input class="input" type="date" aria-label="Dari tanggal" value=${period.from} max=${t} onChange=${(e) => e.currentTarget.value && onChange({ p: 'custom', from: e.currentTarget.value, to: period.to })} />
      <input class="input" type="date" aria-label="Sampai tanggal" value=${period.to} max=${t} onChange=${(e) => e.currentTarget.value && onChange({ p: 'custom', from: period.from, to: e.currentTarget.value })} />
    </div>` : html`<span class="period-label">${periodText(period)}</span>`}
  </div>`;
}

/** Replaces some query values of the current hash route. */
export function setQuery(path, query, changes) {
  const next = { ...query, ...changes };
  if (next.p !== 'custom') { delete next.from; delete next.to; }
  const qs = new URLSearchParams(Object.entries(next).filter(([, v]) => v !== undefined && v !== null && v !== '')).toString();
  location.hash = path + (qs ? '?' + qs : '');
}

// ------------------------------------------------------------------ money & labels

export function Money({ value, dir, sign = false, muted }) {
  const cls = 'money' + (dir ? ' ' + dir : '') + (muted ? ' muted' : '');
  const prefix = sign ? (dir === 'in' ? '+' : dir === 'out' ? '−' : '') : '';
  return html`<span class=${cls}>${prefix}${rupiah(Math.abs(value) * (sign ? 1 : Math.sign(value) || 1))}</span>`;
}

export const SOURCE = { pos: ['POS', 'info'], purchase: ['Pembelian', 'brand'], manual: ['Manual', ''], stock: ['Stock Input', 'warning'] };
export const FLOW = { income: 'Pemasukan', expense: 'Pengeluaran', transfer: 'Pindah saldo (lama)' };

export function SourceBadge({ e }) {
  const [label, kind] = SOURCE[e.source] || [e.source, ''];
  return html`<${Badge} kind=${kind} plain>${label}${e.auto ? ' · otomatis' : ''}<//>`;
}

export function StatusBadge({ e }) {
  if (e.source_type === 'food_waste' && e.direction === 'in') return html`<${Badge} kind="warning" plain>Koreksi<//>`;
  if (e.source_type === 'reversal') return html`<${Badge} kind="warning" plain>Koreksi<//>`;
  if (e.status === 'reversed') return html`<${Badge} kind="danger" plain>Dibatalkan<//>`;
  return null;
}

/** Food Waste is a loss without money leaving: shown without plus or minus, and with its own badge. */
function Amount({ e }) {
  return e.noncash ? html`<span class="money muted">${e.direction === 'in' ? '−' : ''}${rupiah(e.amount)}</span>` : html`<${Money} value=${e.amount} dir=${e.direction} sign />`;
}
const NonCash = ({ e }) => (e.noncash ? html`<${Badge} plain>Bukan uang keluar<//>` : null);

function entryTitle(e) {
  return e.description || e.category?.name || FLOW[e.flow];
}

/** Ledger list: cards on phones, a table on wide screens. Click → detail sheet. */
export function LedgerList({ items, onOpen, showBalance = true }) {
  return html`
    <ul class="ledger cards">
      ${items.map((e) => html`<li><button type="button" class="l-row" onClick=${() => onOpen(e.id)}>
        <div class="l-title">${entryTitle(e)}</div>
        <div class="l-amt"><${Amount} e=${e} /></div>
        <div class="l-meta">${dateTime(e.entry_at)}${e.category ? ' · ' + e.category.name : ''}${outletLabel(e.outlet_name) ? ' · ' + e.outlet_name : ''}
          <div class="tags"><${SourceBadge} e=${e} /><${NonCash} e=${e} /><${StatusBadge} e=${e} /></div></div>
        ${showBalance ? html`<div class="l-bal">${e.balance_after !== null ? 'Saldo ' + rupiah(e.balance_after) : ''}</div>` : null}
      </button></li>`)}
    </ul>
    <div class="ledger-table">
      <table>
        <colgroup><col style="width:96px" /><col /><col style="width:140px" /><col style="width:104px" /><col style="width:98px" /><col style="width:98px" />${showBalance ? html`<col style="width:102px" />` : null}</colgroup>
        <thead><tr><th>Tanggal</th><th>Deskripsi</th><th>Kategori</th><th>Sumber</th><th class="r">Uang Masuk</th><th class="r">Uang Keluar</th>${showBalance ? html`<th class="r">Saldo</th>` : null}</tr></thead>
        <tbody>
          ${items.map((e) => html`<tr onClick=${() => onOpen(e.id)} tabindex="0" onKeyDown=${(ev) => ev.key === 'Enter' && onOpen(e.id)}>
            <td>${dateTime(e.entry_at)}</td>
            <td>${entryTitle(e)}<div class="sub">${e.entry_no}${e.source_ref ? ' · ' + e.source_ref : ''}${outletLabel(e.outlet_name) ? ' · ' + e.outlet_name : ''} <${NonCash} e=${e} /> <${StatusBadge} e=${e} /></div></td>
            <td>${e.category ? e.category.name : '—'}</td>
            <td><${SourceBadge} e=${e} /></td>
            <td class="r">${e.noncash ? '' : e.amount_in ? html`<${Money} value=${e.amount_in} dir="in" />` : ''}</td>
            <td class="r">${e.noncash ? html`<${Amount} e=${e} />` : e.amount_out ? html`<${Money} value=${e.amount_out} dir="out" />` : ''}</td>
            ${showBalance ? html`<td class="r">${e.balance_after !== null ? rupiah(e.balance_after) : '—'}</td>` : null}
          </tr>`)}
        </tbody>
      </table>
    </div>`;
}

// ------------------------------------------------------------------ reference data for forms

/** Income and expense categories for the forms and filters. */
export function useRefs() {
  const { data, error } = useApi('categories');
  return { categories: data, error };
}

/** Shows the low-balance warning from the server and lets the person confirm explicitly. */
function LowBalance({ error, onConfirm, busy }) {
  return html`<div class="alert alert-warning" role="alert"><${Icon} name="alert" />
    <div class="grow stack-sm"><span>${error.message}</span>
      <div><${Button} size="sm" kind="danger" loading=${busy} onClick=${onConfirm}>Tetap simpan<//></div></div></div>`;
}

// ------------------------------------------------------------------ record sheet (uang masuk / uang keluar)

export function RecordSheet(props) {
  if (allOutlets()) return html`<${Sheet} title="Catat transaksi" onClose=${props.onClose}><${ChooseOutlet} what="mencatat transaksi" /><//>`;
  return html`<${RecordForm} ...${props} />`;
}

function RecordForm({ initialType = 'expense', onClose, onDone }) {
  const refs = useRefs();
  // The key travels with the draft: sending the same form again after a lost connection never records it twice.
  const [f, setF, draft] = useDraft('catat', () => ({ key: uid(), type: initialType, amount: '', date: todayLocal(), time: '', category_id: '', description: '', reference: '' }));
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [more, setMore] = useState(!!(f.reference || f.time));
  const set = (k) => (v) => setF((x) => ({ ...x, [k]: v }));
  const fields = errorFields(err);
  const type = f.type;
  const switchType = (t) => { setErr(null); setF((x) => ({ ...x, type: t, category_id: '' })); };

  const submit = async (confirm = false) => {
    setBusy(true);
    setErr(null);
    try {
      const res = await api('entries', { method: 'POST', body: {
        type, amount: f.amount, date: f.date, time: f.time || null, category_id: f.category_id, description: f.description || null,
        reference: f.reference || null, idempotency_key: f.key, confirm_low_balance: confirm,
      } });
      draft.clear();
      toast(type === 'income' ? 'Uang masuk tersimpan.' : 'Uang keluar tersimpan.', 'success');
      onDone?.(res);
      onClose();
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };

  const low = err instanceof ApiError && err.code === 'insufficient_balance';
  const cats = (refs.categories || []).filter((c) => c.active && c.kind === type);
  return html`<${Sheet} title="Catat transaksi" onClose=${busy ? null : onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="primary" loading=${busy && !low} disabled=${!refs.categories || low} onClick=${() => submit(false)}>Simpan<//>`}>
    ${refs.error ? html`<${ErrorBox} error=${refs.error} />` : !refs.categories ? html`<${Loading} rows="4" />` : html`<div class="stack">
      <${DraftNote} draft=${draft} />
      <div class="type-pick" role="tablist" aria-label="Jenis transaksi">
        <button type="button" role="tab" aria-selected=${type === 'income'} class=${'in' + (type === 'income' ? ' on' : '')} onClick=${() => switchType('income')}><${Icon} name="arrowIn" />Uang masuk</button>
        <button type="button" role="tab" aria-selected=${type === 'expense'} class=${'out' + (type === 'expense' ? ' on' : '')} onClick=${() => switchType('expense')}><${Icon} name="arrowOut" />Uang keluar</button>
      </div>
      <${Field} label="Nominal" error=${fields.amount}><${MoneyInput} value=${f.amount} onInput=${set('amount')} invalid=${!!fields.amount} placeholder="0" /><//>
      <${Field} label="Kategori" error=${fields.category_id}><${Select} value=${f.category_id} onChange=${set('category_id')} options=${cats.map((c) => ({ value: c.id, label: c.name }))} placeholder="Pilih kategori" invalid=${!!fields.category_id} /><//>
      <${Field} label="Tanggal" error=${fields.date}><${Input} type="date" value=${f.date} max=${todayLocal()} onInput=${set('date')} invalid=${!!fields.date} /><//>
      <${Field} label="Keterangan (opsional)" error=${fields.description}><${Textarea} value=${f.description} onInput=${set('description')} maxlength="255" rows="2" placeholder=${type === 'expense' ? 'Contoh: beli gas 3 kg' : 'Contoh: modal tambahan dari Owner'} /><//>
      ${more ? html`<div class="grid-2">
        <${Field} label="Jam (opsional)" error=${fields.time}><${Input} type="time" value=${f.time} onInput=${set('time')} invalid=${!!fields.time} /><//>
        <${Field} label="Nomor nota (opsional)" error=${fields.reference}><${Input} value=${f.reference} onInput=${set('reference')} maxlength="100" /><//>
      </div>` : html`<div><${Button} size="sm" kind="ghost" icon="plus" onClick=${() => setMore(true)}>Tambah jam / nomor nota<//></div>`}
      ${low ? html`<${LowBalance} error=${err} busy=${busy} onConfirm=${() => submit(true)} />` : html`<${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />`}
    </div>`}
  <//>`;
}

// ------------------------------------------------------------------ detail sheet

const field = ([label, value, kind]) => html`<dt>${label}</dt><dd>${kind === 'datetime' ? dateTime(value) : kind === 'date' ? dateOnly(value) : value || '—'}</dd>`;

export function EntrySheet({ id, onClose, onChanged }) {
  const [state, setState] = useState({ data: null, error: null });
  const [reverse, setReverse] = useState(false);
  const [current, setCurrent] = useState(id);
  const load = () => api('entries/' + current).then((data) => setState({ data, error: null })).catch((error) => setState({ data: null, error }));
  useEffect(() => { setState({ data: null, error: null }); load(); }, [current]);
  const e = state.data;
  const linked = (r, label) => r ? html`<button type="button" class="list-item" onClick=${() => setCurrent(r.id)}>
      <div class="grow"><div class="title">${label}</div><div class="meta">${r.entry_no} · ${dateTime(r.entry_at)}${r.reason ? ' · Alasan: ' + r.reason : ''}${r.created_by_name ? ' · ' + r.created_by_name : ''}</div></div>
      <${Money} value=${r.amount} dir=${r.direction} sign /><${Icon} name="chevR" class="chev" /></button>` : null;

  return html`<${Sheet} title="Detail transaksi" onClose=${onClose} footer=${e && e.can.reverse ? html`
      <${Button} onClick=${onClose}>Tutup<//>
      <${Button} kind="danger" icon="undo" onClick=${() => setReverse(true)}>Batalkan transaksi<//>` : html`<${Button} onClick=${onClose}>Tutup<//>`}>
    ${state.error ? html`<${ErrorBox} error=${state.error} onRetry=${load} />` : !e ? html`<${Loading} rows="5" />` : html`<div class="stack">
      <div class="between">
        <div class="grow"><div class="subtle">${e.entry_no} · ${FLOW[e.flow]}</div><b style="font-size:16px;overflow-wrap:anywhere">${entryTitle(e)}</b></div>
        <div style="font-size:20px"><${Amount} e=${e} /></div>
      </div>
      <div class="row-wrap"><${SourceBadge} e=${e} /><${NonCash} e=${e} /><${StatusBadge} e=${e} /></div>
      ${e.noncash ? html`<p class="subtle">Kerugian bahan rusak. Uangnya sudah keluar saat bahan dibeli, jadi saldo dan total uang keluar tidak berubah.</p>` : null}
      ${e.status === 'reversed' ? html`<${Alert} kind="warning">Transaksi ini sudah dibatalkan. Catatan asli tetap disimpan; koreksinya ada di bawah.<//>` : null}
      <dl class="kv">
        ${field(['Waktu transaksi', e.entry_at, 'datetime'])}
        ${field(['Hari kerja', e.business_date, 'date'])}
        ${e.outlet_name ? field(['Cabang', e.outlet_name]) : null}
        ${e.category ? field(['Kategori', e.category.name]) : null}
        ${field(['Sumber', e.source_label])}
        ${e.source_ref ? field(['Referensi asal', e.source_ref]) : null}
        ${e.reference ? field(['Referensi', e.reference]) : null}
        ${e.reason ? field(['Alasan', e.reason]) : null}
        ${field(['Dicatat oleh', e.created_by_name || '—'])}
        ${field(['Dicatat pada', e.created_at, 'datetime'])}
      </dl>
      ${e.origin ? html`<section class="card">
        <div class="card-head"><h3>${e.origin.module === 'pos' ? 'Asal: POS' : e.origin.module === 'purchase' ? 'Asal: Pembelian' : e.origin.module === 'stock' ? 'Asal: Laporan barang rusak' : 'Asal'}</h3>
          ${e.origin.url ? html`<a class="btn btn-sm" href=${e.origin.url} target="_blank" rel="noopener"><${Icon} name="link" />Buka</a>` : null}</div>
        <div class="card-body stack-sm">
          <b>${e.origin.title}</b>
          ${e.origin.missing ? html`<p class="subtle">${e.origin.note}</p>` : html`<dl class="kv">${e.origin.fields.map(field)}</dl>`}
        </div>
      </section>` : null}
      ${e.reverses || e.reversed_by.length ? html`<section class="card"><div class="card-head"><h3>Transaksi terkait</h3></div><div class="list">
        ${linked(e.reverses, 'Transaksi yang dikoreksi')}
        ${e.reversed_by.map((r) => linked(r, r.source_type === 'reversal' ? 'Koreksi / pembatalan' : 'Pengembalian (void)'))}
      </div></section>` : null}
      ${!e.can.reverse && (e.source_type === 'pos_sale') && e.status === 'posted' ? html`<p class="subtle">Penjualan POS dibatalkan lewat POS (Void). Cashflow mencatat pengembaliannya otomatis.</p>` : null}
      ${e.source_type === 'food_waste' && e.status === 'posted' && e.direction === 'out' ? html`<p class="subtle">Salah barang atau jumlah? Koreksi atau batalkan laporannya di Stock Input. Catatan ini ikut berubah.</p>` : null}
    </div>`}
    ${reverse ? html`<${ConfirmSheet} title="Batalkan transaksi?" kind="danger" confirmLabel="Ya, batalkan"
      message=${html`Saldo kas akan dikoreksi ${rupiah(e.amount)}. Catatan asli tetap tersimpan dan koreksinya tercatat atas nama Anda.`}
      reason reasonRequired reasonLabel="Alasan pembatalan"
      onConfirm=${async (reason) => { await api(`entries/${e.id}/reverse`, { method: 'POST', body: { reason } }); toast('Transaksi dibatalkan dan dikoreksi.', 'success'); load(); onChanged?.(); }}
      onClose=${() => setReverse(false)} />` : null}
  <//>`;
}

export const canRecord = () => can('cashflow.record');
export const isOwner = () => session.me?.user?.role?.key === 'owner';
