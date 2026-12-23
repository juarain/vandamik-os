import { html, useState, useEffect, useApi, api, can, rupiah, qty, dateTime, dateOnly, relative, uid, toast, toastError, errorFields, navigate, normalizeDecimal, dec, blobUrl, ApiError, outlet } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead, Button, LinkButton, Badge, Chips, SearchBox, Select, Empty, Pager, Sheet, Field, DecimalInput, Input, Alert, ConfirmSheet, Textarea, MoreMenu, Qty, outletLabel } from '../ui.js';
import { useDraft, DraftNote, Fold } from '../kit.js';
import { addUpload, forgetUploads, useUploads, UploadNote, UploadTile } from '../upload.js';

/** The photo of the receipt follows the purchase. Sending it twice only replaces it with itself. */
export function sendReceipt(id, file) {
  const form = new FormData();
  form.append('file', file);
  addUpload({ group: 'nota-' + id, file, send: (j, net) => api(`purchases/${id}/receipt`, { method: 'POST', form, ...net }), onDone: () => toast('Foto nota tersimpan.', 'success') });
}

export const STATUS = {
  draft: ['Draft', ''],
  submitted: ['Menunggu dicek', 'info'],
  returned: ['Perlu Revisi', 'warning'],
  approved: ['Disetujui', 'brand'],
  partially_received: ['Diterima Sebagian', 'warning'],
  received: ['Diterima Lengkap', 'success'],
  rejected: ['Ditolak', 'danger'],
  cancelled: ['Dibatalkan', ''],
};

export function StatusBadge({ status }) {
  const [label, kind] = STATUS[status] || [status, ''];
  return html`<${Badge} kind=${kind}>${label}<//>`;
}

const FILTERS = [
  { value: '', label: 'Semua status' },
  { value: 'ro', label: 'Menunggu konfirmasi (Request Order)' },
  { value: 'submitted', label: 'Menunggu dicek' },
  { value: 'returned', label: 'Perlu revisi' },
  { value: 'draft', label: 'Draft' },
  { value: 'approved,partially_received', label: 'Menunggu barang datang' },
  { value: 'received', label: 'Selesai (diterima)' },
  { value: 'rejected,cancelled', label: 'Ditolak / dibatalkan' },
];

export function PurchaseList({ query }) {
  const viewAll = can('purchase.view_all');
  const [status, setStatus] = useState(query.status || '');
  const [mine, setMine] = useState(!viewAll || query.mine === '1');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const onlyRo = status === 'ro';
  const { data, error, loading, reload } = useApi(onlyRo ? null : 'purchases', { status, mine: mine && viewAll ? 1 : undefined, search, page, supplier_id: query.supplier });
  // Request Orders that wait for confirmation: one row each, until "Konfirmasi jadi pembelian" turns them into a purchase.
  const waiting = useApi((status === '' || onlyRo) && !query.supplier && (onlyRo || page === 1) ? 'request-orders' : null, { status: 'open', search, mine: mine && viewAll ? 1 : undefined, page: onlyRo ? page : 1 });
  const ros = waiting.data?.items || [];
  const filters = FILTERS.some((f) => f.value === status) ? FILTERS : [...FILTERS, { value: status, label: STATUS[status]?.[0] || status }];

  return html`<div>
    <${PageHead} title="Pembelian" actions=${can('purchase.create') ? html`<${LinkButton} kind="primary" size="sm" icon="plus" href="#/beli/baru">Input<//>` : null} />
    <div class="toolbar">
      <${SearchBox} value=${search} onInput=${(v) => { setSearch(v); setPage(1); }} placeholder="Cari nomor, nota, supplier…" />
      <div class=${viewAll ? 'toolbar-row' : ''}>
        <${Select} value=${status} onChange=${(v) => { setStatus(v); setPage(1); }} options=${filters} aria-label="Status" />
        ${viewAll ? html`<${Select} value=${mine ? '1' : ''} onChange=${(v) => { setMine(v === '1'); setPage(1); }} options=${[{ value: '', label: 'Semua orang' }, { value: '1', label: 'Milik saya' }]} aria-label="Pembuat" />` : null}
      </div>
    </div>
    ${waiting.error ? html`<${ErrorBox} error=${waiting.error} onRetry=${waiting.reload} />` : ros.length ? html`<section class="stack-sm" style="margin-bottom:16px">
      <div class="between"><h2 class="section-title">Menunggu konfirmasi</h2><span class="subtle">${waiting.data.total} Request Order</span></div>
      <ul class="list card">${(onlyRo ? ros : ros.slice(0, 5)).map((r) => html`<li><a class="list-item" href=${'#/ro/' + r.id}>
        <div class="grow">
          <div class="title">${r.seller || 'Tanpa supplier'}</div>
          <div class="meta">${r.number} · ${dateOnly(r.order_date)} · ${r.line_count} bahan${viewAll && !r.is_mine ? ' · ' + r.created_by_name : ''}${outletLabel(r.outlet_name) ? ' · ' + r.outlet_name : ''}</div>
          ${r.items_text ? html`<div class="meta ellipsis">${r.items_text}</div>` : null}
          <div style="margin-top:4px"><${Badge} kind="info">Menunggu konfirmasi<//></div>
        </div>
        <div class="right"><span class="amount">${rupiah(r.est_total)}</span><span class="sub-amount">estimasi</span></div>
      </a></li>`)}</ul>
      ${onlyRo ? html`<${Pager} page=${waiting.data.page} perPage=${waiting.data.per_page} total=${waiting.data.total} onPage=${setPage} />`
        : waiting.data.total > 5 ? html`<${Button} block size="sm" onClick=${() => { setStatus('ro'); setPage(1); }}>Lihat semua ${waiting.data.total} yang menunggu<//>` : null}
    </section>` : onlyRo && waiting.data ? html`<${Empty} icon="clipboard" title="Tidak ada Request Order yang menunggu">Request Order baru akan tampil di sini sampai dikonfirmasi jadi pembelian.<//>` : onlyRo ? html`<${Loading} />` : null}
    ${onlyRo ? null : loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0 ? (ros.length ? null : html`<${Empty} icon="list" title="Tidak ada pembelian">${status ? 'Coba status lain.' : 'Pembelian yang diinput akan tampil di sini.'}<//>`) : html`
    ${ros.length ? html`<h2 class="section-title" style="margin-bottom:8px">Pembelian</h2>` : null}
    <ul class="list card">
      ${data.items.map((p) => html`<li><a class="list-item" href=${'#/beli/' + p.id}>
        <div class="grow">
          <div class="title">${p.seller}${p.duplicate_suspect ? html` <${Badge} kind="danger" plain>Nota ganda?<//>` : null}</div>
          <div class="meta">${p.number} · ${dateOnly(p.purchase_date)} · ${p.line_count} bahan${viewAll && !p.is_mine ? ' · ' + p.created_by_name : ''}${outletLabel(p.outlet_name) ? ' · ' + p.outlet_name : ''}</div>
        </div>
        <div class="right"><span class="amount">${rupiah(p.total)}</span><${StatusBadge} status=${p.status} /></div>
      </a></li>`)}
    </ul>
    <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

export function PurchaseDetail({ params }) {
  const { data, error, loading, reload } = useApi('purchases/' + params.id);
  const [dialog, setDialog] = useState(null);
  const [photo, setPhoto] = useState(null);
  const receipt = useUploads('nota-' + params.id);
  const stored = receipt.some((j) => j.state === 'done');
  useEffect(() => { if (stored) { forgetUploads((j) => j.group === 'nota-' + params.id); reload(); } }, [stored]);

  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${PageHead} title="Pembelian" back="#/beli" /><${ErrorBox} error=${error} onRetry=${reload} />`;
  const p = data;
  const c = p.can;

  const act = (action, body = {}) => api(`purchases/${p.id}/${action}`, { method: 'POST', body }).then(() => { reload(); });
  const approve = async () => {
    try {
      await act('approve', {});
      toast('Pembelian disetujui. Konfirmasi penerimaan saat barang datang.', 'success');
    } catch (e) {
      if (e instanceof ApiError && e.code === 'duplicate_invoice') setDialog({ kind: 'duplicate', then: 'approve', duplicates: e.details.duplicates || [] });
      else toastError(e);
    }
  };
  const showPhoto = async () => {
    try { setPhoto(await blobUrl(`purchases/${p.id}/receipt`)); } catch (e) { toastError(e); }
  };

  return html`<div class="stack-lg">
    <${PageHead} title=${p.seller} subtitle=${p.number + ' · ' + dateOnly(p.purchase_date)} back="#/beli" />

    <section class="card card-pad stack">
      <div class="between"><${StatusBadge} status=${p.status} /><b class="num" style="font-size:20px">${rupiah(p.total)}</b></div>
      ${p.status === 'returned' && p.review_note ? html`<${Alert} kind="warning"><b>Perlu revisi:</b> ${p.review_note}<//>` : null}
      ${p.status === 'rejected' && p.review_note ? html`<${Alert} kind="danger"><b>Ditolak:</b> ${p.review_note}<//>` : null}
      ${p.status === 'submitted' && p.is_mine && !c.approve ? html`<${Alert} kind="info">Sudah dikirim ke Admin. Stok bertambah setelah Admin mengonfirmasi barang diterima.<//>` : null}
      ${p.status === 'submitted' && c.receive ? html`<${Alert} kind="info">Periksa bahan di bawah. Jika barang sudah datang, tekan <b>Terima barang</b> — stok bertambah sesuai jumlah yang diterima.<//>` : null}
      ${p.duplicates.length ? html`<${Alert} kind="warning"><b>Nomor nota sama</b> dengan ${p.duplicates.map((d) => d.number + ' (' + d.status_label + ')').join(', ')}. Periksa agar stok tidak tercatat dua kali.<//>` : null}
      <dl class="kv">
        <dt>Supplier/Toko</dt><dd>${p.supplier_name || (p.store_name ? p.store_name + ' (toko)' : '—')}</dd>
        <dt>Nomor nota</dt><dd>${p.invoice_no || '—'}</dd>
        ${outlet().items.length > 1 ? html`<dt>Cabang</dt><dd>${p.outlet_name}</dd>` : null}
        <dt>Diinput oleh</dt><dd>${p.created_by_name}</dd>
        ${p.submitted_at ? html`<dt>Dikirim</dt><dd>${dateTime(p.submitted_at)}</dd>` : null}
        ${p.reviewed_by_name ? html`<dt>Diperiksa oleh</dt><dd>${p.reviewed_by_name}</dd>` : null}
      </dl>
      ${p.notes ? html`<p class="muted" style="white-space:pre-wrap">${p.notes}</p>` : null}
      ${receipt.length ? html`<div class="photo-row">${receipt.map((j) => html`<${UploadTile} key=${j.key} job=${j} />`)}</div><${UploadNote} jobs=${receipt} />` : null}
      ${p.has_receipt && !receipt.length ? html`<div><${Button} size="sm" icon="eye" onClick=${showPhoto}>Lihat foto nota<//></div>` : null}
    </section>

    ${p.request_order ? html`<${PlanCompare} p=${p} />` : null}

    <section class="card">
      <div class="card-head"><h3>Bahan</h3><span class="subtle">${p.lines.length} baris</span></div>
      <ul class="list">${p.lines.map((l) => html`<li class="list-item static top">
        <div class="grow">
          <div class="title">${l.item_name}</div>
          <div class="meta"><${Qty} value=${l.qty} unit=${l.unit_label} /> × <span class="qty-u">${rupiah(l.unit_price)}</span>${l.unit_label !== l.base_unit ? html` · = <${Qty} value=${l.qty_base} unit=${l.base_unit} />` : null}</div>
          ${['approved', 'partially_received', 'received'].includes(p.status) || dec.pos(l.qty_received_base) ? html`<div class="meta">Diterima <span class="qty-u">${qty(l.qty_received_base)} / ${qty(l.qty_base)} <span class="u">${l.base_unit}</span></span></div>` : null}
          ${l.notes ? html`<div class="meta">${l.notes}</div>` : null}
        </div>
        <b class="amount">${rupiah(l.subtotal)}</b>
      </li>`)}</ul>
      <div class="card-foot"><dl class="kv">
        <dt>Subtotal</dt><dd class="num">${rupiah(p.subtotal)}</dd>
        ${dec.pos(p.extra_cost) ? html`<dt>Biaya tambahan</dt><dd class="num">${rupiah(p.extra_cost)}</dd>` : null}
        ${dec.pos(p.discount) ? html`<dt>Diskon</dt><dd class="num">−${rupiah(p.discount)}</dd>` : null}
        <dt><b>Total</b></dt><dd class="num" style="font-size:16px">${rupiah(p.total)}</dd>
      </dl></div>
    </section>

    ${p.receivings.length ? html`<section class="card">
      <div class="card-head"><h3>Penerimaan barang</h3></div>
      <ul class="list">${p.receivings.map((r) => html`<li class="card-body stack-sm">
        <div class="between"><b>${r.number}</b>${r.status === 'reversed' ? html`<${Badge} kind="danger">Dibatalkan<//>` : html`<${Badge} kind="success">Masuk stok<//>`}</div>
        <div class="subtle">${dateTime(r.received_at)} · ${r.by}</div>
        ${r.items.map((i) => html`<div class="between" style="font-size:13.5px;align-items:flex-start"><span class="grow wrap-anywhere">${i.item_name}</span><span class="right"><${Qty} value=${i.qty_received_base} unit=${i.base_unit} signed />${dec.pos(i.qty_rejected) ? html`<div class="subtle"><${Qty} value=${i.qty_rejected} unit=${i.unit_label} /> ditolak</div>` : null}</span></div>
          ${i.condition_note ? html`<div class="subtle">${i.condition_note}</div>` : null}`)}
        ${r.notes ? html`<div class="subtle">${r.notes}</div>` : null}
        ${r.status === 'reversed' ? html`<div class="subtle">Dibatalkan ${dateTime(r.reversed_at)} oleh ${r.reversed_by}: ${r.reverse_reason}</div>` : c.reverse_receiving ? html`<div><${Button} size="sm" kind="danger" icon="undo" onClick=${() => setDialog({ kind: 'reverse', receiving: r })}>Batalkan penerimaan ini<//></div>` : null}
      </li>`)}</ul>
    </section>` : null}

    <${Fold} title="Riwayat status" hint=${p.history.length + ' catatan'} icon="clock"><ul class="timeline">${p.history.map((h) => html`<li><b>${h.to_label}</b> · ${h.by}<div class="subtle">${dateTime(h.at)}</div>${h.note ? html`<div class="muted" style="font-size:13.5px">${h.note}</div>` : null}</li>`)}</ul><//>

    ${c.receive || c.submit || c.edit || c.approve || c.return || c.close || c.reject || c.cancel ? html`<div class="sticky-foot no-print">
      <div class="btn-row">
        ${c.receive ? html`<${Button} kind="success" icon="truck" onClick=${() => setDialog({ kind: 'receive' })}>Terima barang<//>`
          : c.submit ? html`<${Button} kind="primary" icon="check" onClick=${() => setDialog({ kind: 'confirm', action: 'submit', title: 'Kirim ke Admin?', message: 'Setelah dikirim, pembelian tidak dapat diubah kecuali dikembalikan Admin.', label: 'Kirim' })}>Kirim ke Admin<//>`
          : c.edit ? html`<${LinkButton} icon="edit" href=${'#/beli/' + p.id + '/ubah'}>Ubah<//>` : null}
        <${MoreMenu} iconOnly items=${[
          { label: 'Kirim ke Admin', icon: 'check', hidden: !c.submit || !c.receive, onClick: () => setDialog({ kind: 'confirm', action: 'submit', title: 'Kirim ke Admin?', label: 'Kirim' }) },
          { label: 'Ubah', icon: 'edit', hidden: !c.edit || (!c.receive && !c.submit), onClick: () => navigate('/beli/' + p.id + '/ubah') },
          { label: 'Setujui (barang belum datang)', icon: 'check', hidden: !c.approve, onClick: approve },
          { label: 'Kembalikan ke Staff', icon: 'undo', hidden: !c.return, onClick: () => setDialog({ kind: 'confirm', action: 'return', title: 'Kembalikan ke Staff', message: 'Staff dapat memperbaiki lalu mengirim ulang.', label: 'Kembalikan', reason: 'Catatan untuk Staff', required: true }) },
          { label: 'Selesaikan (sisa tidak datang)', icon: 'check', hidden: !c.close, onClick: () => setDialog({ kind: 'confirm', action: 'close', title: 'Selesaikan pembelian?', message: 'Sisa barang yang belum datang dianggap tidak akan datang. Stok tidak berubah.', label: 'Selesaikan', reason: 'Alasan', required: true }) },
          { label: 'Tolak', icon: 'x', danger: true, hidden: !c.reject, onClick: () => setDialog({ kind: 'confirm', action: 'reject', title: 'Tolak pembelian?', label: 'Tolak', danger: true, reason: 'Alasan penolakan', required: true }) },
          { label: 'Batalkan pembelian', icon: 'trash', danger: true, hidden: !c.cancel, onClick: () => setDialog({ kind: 'confirm', action: 'cancel', title: 'Batalkan pembelian?', message: 'Pembelian tetap tersimpan dengan status Dibatalkan.' + (p.request_order ? ' Request Order ' + p.request_order.number + ' kembali menunggu konfirmasi.' : ''), label: 'Batalkan', danger: true, reason: 'Alasan' }) },
        ]} />
      </div>
    </div>` : null}

    ${dialog?.kind === 'confirm' ? html`<${ConfirmSheet} title=${dialog.title} message=${dialog.message} confirmLabel=${dialog.label} kind=${dialog.danger ? 'danger' : 'primary'}
      reason=${!!dialog.reason} reasonLabel=${dialog.reason} reasonRequired=${dialog.required} onClose=${() => setDialog(null)}
      onConfirm=${async (note) => { await act(dialog.action, { note: note || undefined }); toast('Berhasil disimpan.', 'success'); }} />` : null}
    ${dialog?.kind === 'duplicate' ? html`<${ConfirmSheet} title="Nomor nota sama" kind="primary" confirmLabel="Sudah saya periksa, lanjutkan"
      message=${'Nota ini sama dengan: ' + dialog.duplicates.map((d) => d.number + ' (' + d.status_label + ', ' + d.by + ')').join(', ') + '. Lanjutkan hanya jika ini memang pembelian yang berbeda.'}
      onClose=${() => setDialog(null)} onConfirm=${async () => { await act('approve', { confirm_duplicate: true }); toast('Pembelian disetujui.', 'success'); }} />` : null}
    ${dialog?.kind === 'reverse' ? html`<${ConfirmSheet} title=${'Batalkan ' + dialog.receiving.number + '?'} kind="danger" confirmLabel="Batalkan penerimaan"
      message="Stok dari penerimaan ini dikurangi kembali. Riwayat tetap tersimpan." reason reasonLabel="Alasan" reasonRequired onClose=${() => setDialog(null)}
      onConfirm=${async (reason) => { await api(`receivings/${dialog.receiving.id}/reverse`, { method: 'POST', body: { reason } }); reload(); toast('Penerimaan dibatalkan.', 'success'); }} />` : null}
    ${dialog?.kind === 'receive' ? html`<${ReceiveSheet} purchase=${p} onClose=${() => setDialog(null)} onDone=${() => { setDialog(null); reload(); }} />` : null}
    ${photo ? html`<${Sheet} title="Foto nota" onClose=${() => { URL.revokeObjectURL(photo); setPhoto(null); }} wide><img class="photo-thumb" src=${photo} alt="Foto nota pembelian" /><//>` : null}
  </div>`;
}

/** Plan (Request Order) vs actual purchase, line by line. */
function PlanCompare({ p }) {
  const ro = p.request_order;
  const actual = Object.fromEntries(p.lines.map((l) => [l.item_id, l]));
  const rows = [...ro.lines.map((pl) => ({ name: pl.item_name, plan: pl, act: actual[pl.item_id] })),
    ...p.lines.filter((l) => !ro.lines.some((pl) => pl.item_id === l.item_id)).map((l) => ({ name: l.item_name, plan: null, act: l }))];
  const diff = dec.sub(p.total, ro.est_total);
  return html`<section class="card">
    <div class="card-head"><h3>Rencana vs aktual</h3><a class="subtle" href=${'#/ro/' + ro.id}>${ro.number}</a></div>
    <table class="table rtable">
      <colgroup><col /><col style="width:28%" /><col style="width:28%" /></colgroup>
      <thead><tr><th>Bahan</th><th class="num">Rencana</th><th class="num">Aktual</th></tr></thead>
      <tbody>${rows.map((r) => html`<tr>
        <td class="lead">${r.name}</td>
        <td class="num" data-label="Rencana">${r.plan ? html`<span><${Qty} value=${r.plan.qty} unit=${r.plan.unit_label} /><div class="subtle">${rupiah(r.plan.subtotal)}</div></span>` : html`<span class="subtle">—</span>`}</td>
        <td class="num" data-label="Aktual">${r.act ? html`<span><${Qty} value=${r.act.qty} unit=${r.act.unit_label} /><div class="subtle">${rupiah(r.act.subtotal)}</div></span>` : html`<span class="subtle">tidak dibeli</span>`}</td>
      </tr>`)}</tbody>
      <tfoot><tr><td class="lead">Total</td><td class="num" data-label="Estimasi">${rupiah(ro.est_total)}</td><td class="num" data-label="Aktual">${rupiah(p.total)}</td></tr></tfoot>
    </table>
    <div class="card-foot subtle">${dec.cmp(diff, '0') === 0 ? 'Sesuai estimasi.' : diff.startsWith('-') ? `Lebih hemat ${rupiah(diff.replace('-', ''))} dari estimasi.` : `Lebih mahal ${rupiah(diff)} dari estimasi.`}</div>
  </section>`;
}

/** Admin confirms what physically arrived. Only these quantities enter stock. */
function ReceiveSheet({ purchase, onClose, onDone }) {
  const open = purchase.lines.filter((l) => dec.pos(l.qty_remaining_base));
  const [form, setForm, draft] = useDraft(`terima-${purchase.id}-${purchase.version ?? ''}`, () => ({ rows: Object.fromEntries(open.map((l) => [l.id, { qty: l.qty_remaining, rejected: '', note: '', all: true }])), notes: '' }));
  const rows = Object.fromEntries(open.map((l) => [l.id, form.rows[l.id] || { qty: l.qty_remaining, rejected: '', note: '', all: true }]));
  const { notes } = form;
  const setNotes = (v) => setForm((x) => ({ ...x, notes: v }));
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [key] = useState(uid());
  const [dup, setDup] = useState(null);
  const fields = errorFields(err);
  const set = (id, patch) => setForm((x) => ({ ...x, rows: { ...x.rows, [id]: { ...rows[id], ...patch } } }));

  const submit = async (confirmDuplicate = false) => {
    setBusy(true);
    setErr(null);
    try {
      await api(`purchases/${purchase.id}/receive`, {
        method: 'POST',
        body: {
          idempotency_key: key,
          notes,
          confirm_duplicate: confirmDuplicate || undefined,
          lines: open.map((l) => {
            const r = rows[l.id];
            return r.all ? { purchase_item_id: l.id, receive_all: true, qty_rejected: normalizeDecimal(r.rejected) || undefined, condition_note: r.note }
              : { purchase_item_id: l.id, qty: normalizeDecimal(r.qty) ?? '0', qty_rejected: normalizeDecimal(r.rejected) || undefined, condition_note: r.note };
          }),
        },
      });
      draft.clear();
      toast('Penerimaan dicatat. Stok sudah bertambah.', 'success');
      onDone();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'duplicate_invoice') setDup(e.details.duplicates || []);
      else setErr(e);
      setBusy(false);
    }
  };

  return html`<${Sheet} title="Terima barang" wide onClose=${busy ? null : onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//>
      <${Button} kind="success" icon="check" loading=${busy} onClick=${() => submit(false)}>Konfirmasi diterima<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Alert} kind="info">Isi jumlah yang <b>benar-benar datang</b>. Barang yang belum datang bisa diterima nanti (penerimaan sebagian).<//>
      ${dup ? html`<${Alert} kind="warning"><div class="stack-sm"><span><b>Nomor nota sama</b> dengan ${dup.map((d) => d.number).join(', ')}. Pastikan ini bukan nota yang sama.</span>
        <div><${Button} size="sm" kind="primary" onClick=${() => submit(true)}>Sudah diperiksa, terima<//></div></div><//>` : null}
      ${fields.lines ? html`<${Alert} kind="danger">${fields.lines}<//>` : null}
      ${open.map((l, i) => {
        const r = rows[l.id];
        const n = r.all ? l.qty_remaining : normalizeDecimal(r.qty);
        const base = n !== null ? dec.mul(n, l.unit_factor) : null;
        return html`<div class="line-card stack" key=${l.id}>
          <div class="between"><b>${l.item_name}</b><span class="subtle num">Sisa ${qty(l.qty_remaining)} ${l.unit_label}</span></div>
          <label class="check"><input type="checkbox" checked=${r.all} onChange=${(e) => set(l.id, { all: e.currentTarget.checked, qty: l.qty_remaining })} />Semua sisa datang (${qty(l.qty_remaining)} ${l.unit_label})</label>
          ${r.all ? null : html`<${Field} label=${'Jumlah diterima (' + l.unit_label + ')'} error=${fields[`lines.${i}.qty`]}>
            <${DecimalInput} value=${r.qty} onInput=${(v) => set(l.id, { qty: v })} invalid=${!!fields[`lines.${i}.qty`]} />
          <//>`}
          ${base !== null && l.unit_label !== l.base_unit ? html`<span class="subtle">= ${qty(base)} ${l.base_unit} masuk stok</span>` : null}
          <div class="grid-2 collapse">
            <${Field} label="Rusak / ditolak (opsional)"><${DecimalInput} value=${r.rejected} onInput=${(v) => set(l.id, { rejected: v })} placeholder="0" /><//>
            <${Field} label="Keterangan"><${Input} value=${r.note} onInput=${(v) => set(l.id, { note: v })} maxlength="255" placeholder="Mis. 2 pack penyok" /><//>
          </div>
        </div>`;
      })}
      <${Field} label="Catatan penerimaan (opsional)"><${Textarea} value=${notes} onInput=${setNotes} maxlength="1000" /><//>
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
      ${Object.keys(fields).length && !fields.lines ? html`<${Alert} kind="danger">${Object.values(fields)[0]}<//>` : null}
    </div>
  <//>`;
}
