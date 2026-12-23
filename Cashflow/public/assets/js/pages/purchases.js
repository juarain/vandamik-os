import { html, useState, useApi, api, uid, rupiah, dateOnly, dateTime, todayLocal, toast, allOutlets, errorFields, ApiError } from '../lib.js';
import { Icon, Loading, ErrorBox, Empty, Chips, SearchBox, Pager, Button, PageHead, Sheet, Field, Input, MoneyInput, Textarea, Alert, Badge, outletLabel } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';
import { setQuery, LedgerList, EntrySheet, canRecord } from '../cf.js';

const FILTERS = [
  { value: 'open', label: 'Belum lunas' },
  { value: 'unpaid', label: 'Belum dibayar' },
  { value: 'partial', label: 'Sebagian' },
  { value: 'paid', label: 'Lunas' },
  { value: 'attention', label: 'Perlu dicek' },
  { value: 'all', label: 'Semua' },
];
const PAY_KIND = { unpaid: 'danger', partial: 'warning', paid: 'success', over: 'warning', refund_due: 'danger', none: '' };

export function PayBadge({ p }) {
  return html`<${Badge} kind=${PAY_KIND[p.pay_status] || ''}>${p.pay_status_label}<//>`;
}

export function Purchases({ query }) {
  const status = FILTERS.some((f) => f.value === query.status) ? query.status : 'open';
  const page = Number(query.page || 1);
  const { data, error, loading, reload } = useApi('purchases', { status, search: query.search, page });
  const go = (c) => setQuery('/pembelian', query, { page: undefined, ...c });

  return html`<div>
    <${PageHead} title="Pembayaran Pembelian" subtitle="Pembelian dari Inventory & Purchase. Uang keluar dicatat saat dibayar, bukan saat barang dibeli." />
    <div class="toolbar">
      <${Chips} value=${status} options=${FILTERS} onChange=${(v) => go({ status: v })} />
      <${SearchBox} value=${query.search || ''} placeholder="Cari nomor pembelian, nota, supplier…" onInput=${(v) => go({ search: v })} />
    </div>
    ${loading && !data ? html`<${Loading} rows="5" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data.available ? html`<${Empty} icon="cart" title="Modul Purchase belum terpasang di database ini" />` : html`
      ${data.summary ? html`<div class="grid-2" style="margin-bottom:12px">
        <div class="card stat"><div class="label">Belum lunas</div><div class="value">${data.summary.open_count}</div></div>
        <div class="card stat"><div class="label">Sisa tagihan</div><div class="value money" style="font-size:17px">${rupiah(data.summary.open_remaining)}</div></div>
      </div>` : null}
      ${data.summary?.attention && status !== 'attention' ? html`<div style="margin-bottom:12px"><${Alert} kind="warning">${data.summary.attention} pembelian perlu dicek (dibatalkan setelah dibayar atau lebih bayar). <a href="#/pembelian?status=attention">Lihat</a><//></div>` : null}
      <p class="subtle" style="margin:-4px 0 8px">Menampilkan pembelian sejak ${dateOnly(data.start_date)} (tanggal mulai Cashflow).</p>
      ${data.items.length === 0 ? html`<${Empty} icon="check" title=${status === 'open' ? 'Semua pembelian sudah lunas' : 'Tidak ada pembelian'} />` : html`
        <ul class="list card">
          ${data.items.map((p) => html`<li><a class="list-item" href=${'#/pembelian/' + p.id}>
            <div class="grow"><div class="title">${p.supplier || 'Tanpa supplier'}</div>
              <div class="meta">${p.purchase_no} · ${dateOnly(p.purchase_date)} · ${p.status_label}${p.invoice_no ? ' · Nota ' + p.invoice_no : ''}${outletLabel(p.outlet_name) ? ' · ' + p.outlet_name : ''}</div></div>
            <div class="right"><b class="amount">${rupiah(p.payable)}</b>
              ${p.remaining > 0 && p.paid > 0 ? html`<span class="sub-amount">sisa ${rupiah(p.remaining)}</span>` : null}
              <${PayBadge} p=${p} /></div>
            <${Icon} name="chevR" class="chev" /></a></li>`)}
        </ul>
        <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${(pg) => go({ page: pg })} />`}
    `}
  </div>`;
}

function MoveSheet({ p, kind, onClose, onDone }) {
  const [f, setF, draft] = useDraft(`bayar-${kind}-${p.id}`, () => ({ key: uid(), amount: String(kind === 'payment' ? Math.max(0, p.remaining) : p.paid), date: todayLocal(), time: '', note: '' }));
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const set = (k) => (v) => setF((x) => ({ ...x, [k]: v }));
  const fields = errorFields(err);
  const low = err instanceof ApiError && err.code === 'insufficient_balance';
  const submit = async (confirm = false) => {
    setBusy(true);
    setErr(null);
    try {
      const res = await api(`purchases/${p.id}/${kind === 'payment' ? 'payments' : 'refunds'}`, { method: 'POST', body: { amount: f.amount, date: f.date, time: f.time || null, note: f.note || null, idempotency_key: f.key, confirm_low_balance: confirm } });
      draft.clear();
      toast(kind === 'payment' ? 'Pembayaran tercatat sebagai uang keluar.' : 'Pengembalian dana tercatat sebagai uang masuk.', 'success');
      onDone(res);
      onClose();
    } catch (e) {
      setErr(e);
      setBusy(false);
    }
  };
  return html`<${Sheet} title=${kind === 'payment' ? 'Bayar pembelian' : 'Catat pengembalian dana'} onClose=${busy ? null : onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="primary" loading=${busy && !low} disabled=${low} onClick=${() => submit(false)}>Simpan<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <dl class="kv"><dt>Pembelian</dt><dd>${p.purchase_no}</dd><dt>Total tagihan</dt><dd>${rupiah(p.payable)}</dd><dt>Sudah dibayar</dt><dd>${rupiah(p.paid)}</dd>
        ${kind === 'payment' ? html`<dt>Sisa</dt><dd>${rupiah(p.remaining)}</dd>` : null}</dl>
      <${Field} label=${kind === 'payment' ? 'Nominal dibayar' : 'Nominal dikembalikan supplier'} hint=${kind === 'payment' ? 'Boleh sebagian. Sisanya bisa dibayar nanti.' : null} error=${fields.amount}><${MoneyInput} value=${f.amount} onInput=${set('amount')} invalid=${!!fields.amount} /><//>
      <div class="grid-2">
        <${Field} label="Tanggal" error=${fields.date}><${Input} type="date" value=${f.date} max=${todayLocal()} onInput=${set('date')} /><//>
        <${Field} label="Jam (opsional)" error=${fields.time}><${Input} type="time" value=${f.time} onInput=${set('time')} /><//>
      </div>
      <${Field} label="Catatan (opsional)" error=${fields.note}><${Textarea} rows="2" value=${f.note} onInput=${set('note')} maxlength="255" /><//>
      ${low ? html`<div class="alert alert-warning" role="alert"><${Icon} name="alert" /><div class="grow stack-sm"><span>${err.message}</span>
        <div><${Button} size="sm" kind="danger" loading=${busy} onClick=${() => submit(true)}>Tetap simpan<//></div></div></div>`
        : err && !Object.keys(fields).length ? html`<${ErrorBox} error=${err} />` : null}
    </div>
  <//>`;
}

export function PurchaseDetail({ params }) {
  const { data: p, error, loading, reload } = useApi('purchases/' + params.id);
  const [move, setMove] = useState(null);
  const [open, setOpen] = useState(null);
  if (loading && !p) return html`<${Loading} rows="5" />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const pct = p.payable > 0 ? Math.min(100, Math.round((Math.max(0, p.paid) / p.payable) * 100)) : 0;
  return html`<div class="stack-lg">
    <${PageHead} back="#/pembelian" title=${p.supplier || 'Pembelian'} subtitle=${`${p.purchase_no} · ${dateOnly(p.purchase_date)} · ${p.status_label}`} />
    <section class="card card-pad stack">
      <div class="between"><span class="subtle">Status pembayaran</span><${PayBadge} p=${p} /></div>
      <div class="big-number">${rupiah(p.payable)}<small>total tagihan</small></div>
      <div class="progress" role="progressbar" aria-valuenow=${pct} aria-valuemin="0" aria-valuemax="100" aria-label="Sudah dibayar"><span style=${`width:${pct}%`} /></div>
      <dl class="kv"><dt>Sudah dibayar</dt><dd>${rupiah(p.paid)}</dd><dt>${p.remaining >= 0 ? 'Sisa' : 'Perlu dikembalikan'}</dt><dd>${rupiah(Math.abs(p.remaining))}</dd>
        ${p.invoice_no ? html`<dt>Nota</dt><dd>${p.invoice_no}</dd>` : null}<dt>Diinput oleh</dt><dd>${p.created_by_name || '—'}</dd></dl>
      ${p.pay_status === 'refund_due' ? html`<${Alert} kind="warning">Pembelian ini ${p.status_label.toLowerCase()} tetapi sudah dibayar ${rupiah(p.paid)}. Bila supplier mengembalikan uangnya, catat pengembalian dana.<//>` : null}
      ${p.pay_status === 'over' ? html`<${Alert} kind="warning">Pembayaran melebihi total tagihan (total pembelian mungkin diubah). Catat pengembalian bila supplier mengembalikan kelebihannya.<//>` : null}
      ${allOutlets() && (p.can.pay || p.can.refund) ? html`<p class="subtle">Pilih cabang di bagian atas untuk mencatat pembayaran.</p>` : canRecord() ? html`<div class="row-wrap">
        ${p.can.pay ? html`<${Button} kind="primary" icon="wallet" onClick=${() => setMove('payment')}>Bayar<//>` : null}
        ${p.can.refund ? html`<${Button} icon="undo" onClick=${() => setMove('refund')}>Catat pengembalian dana<//>` : null}
      </div>` : null}
    </section>
    <section class="card"><div class="card-head"><h3>Riwayat pembayaran</h3></div>
      ${p.entries.length ? html`<${LedgerList} items=${p.entries} onOpen=${setOpen} showBalance=${false} />` : html`<${Empty} icon="wallet" title="Belum ada pembayaran" >Pembelian ini belum mengurangi saldo kas.<//>`}
    </section>
    <section class="card"><div class="card-head"><h3>Barang</h3></div>
      <ul class="list">${p.lines.map((l) => html`<li class="list-item static"><div class="grow"><div class="title">${l.name}</div><div class="meta">${l.qty.replace('.', ',')} ${l.unit}</div></div><b class="amount">${rupiah(l.subtotal)}</b></li>`)}</ul>
    </section>
    ${move ? html`<${MoveSheet} p=${p} kind=${move} onClose=${() => setMove(null)} onDone=${reload} />` : null}
    ${open ? html`<${EntrySheet} id=${open} onClose=${() => setOpen(null)} onChanged=${reload} />` : null}
  </div>`;
}
