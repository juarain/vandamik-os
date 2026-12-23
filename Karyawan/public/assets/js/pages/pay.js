// Pay: the employee's own estimate and payslips (PDF); Admin payroll runs, payslips and payments with proof.
import { html, useState, useApi, api, download, toast, uid, rupiah, dateOnly, todayLocal, addDays } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Input, Select, MoneyInput, PageHead, Sheet, ConfirmSheet, Pager, Segmented, MoreMenu, Photo, PhotoViewer } from '../ui.js';
import { PhotoPick } from '../kit.js';
import { PayBadge, RunBadge, minutes, sendStaged } from '../hr.js';

const period = (a) => dateOnly(a.period_start) + ' – ' + dateOnly(a.period_end);

function Lines({ lines }) {
  const earn = lines.filter((l) => l.kind === 'earning');
  const ded = lines.filter((l) => l.kind === 'deduction');
  const row = (l, sign) => html`<li class="pay-line" key=${l.id || l.label}>
    <div class="grow"><div>${l.label}</div>
      ${l.quantity !== null && l.rate !== null && Number(l.quantity) !== 1 ? html`<div class="subtle">${Number(l.quantity).toLocaleString('id-ID')} × ${rupiah(l.rate)}</div>` : null}</div>
    <b class=${sign === '-' ? 'minus' : ''}>${sign === '-' ? '−' : ''}${rupiah(l.amount)}</b>
  </li>`;
  return html`<ul class="plain-list pay-lines">
    ${earn.map((l) => row(l, '+'))}
    ${ded.length ? html`<li class="section-title" style="margin-top:8px">Potongan</li>` : null}
    ${ded.map((l) => row(l, '-'))}
  </ul>`;
}

function Stats({ s }) {
  const parts = [
    `${s.days_present} hari hadir`, `kerja ${minutes(s.worked_minutes)}`,
    s.late_count ? `${s.late_count}× terlambat` : null, s.overtime_minutes ? `lembur ${minutes(s.overtime_minutes)}` : null,
    s.open_days ? `${s.open_days} hari belum ditutup (belum dihitung)` : null, s.absent_days ? `${s.absent_days} hari tidak hadir` : null, s.excused_days ? `${s.excused_days} hari izin` : null,
  ].filter(Boolean);
  return html`<p class="sum-line">${parts.join(' · ')}</p>`;
}

/** Payments of one slip with their proof photo. */
function Payments({ items, onView, action }) {
  if (!items.length) return null;
  return html`<ul class="plain-list pay-lines">${items.map((x) => html`<li class="pay-line" key=${x.id} style=${x.reversed_at ? 'opacity:.6' : ''}>
    ${x.proof_photo ? html`<${Photo} src=${x.proof_photo} alt="Bukti pembayaran" onClick=${() => onView(x.proof_photo)} />` : null}
    <div class="grow"><div>Dibayar ${dateOnly(x.paid_on)} · ${x.method}</div>
      ${x.note ? html`<div class="subtle">${x.note}</div>` : null}
      ${x.reversed_at ? html`<div class="subtle minus">Dibatalkan${x.reverse_reason ? ': ' + x.reverse_reason : ''}</div>` : null}
      ${!x.reversed_at && action ? action(x) : null}</div>
    <b>${rupiah(x.amount)}</b>
  </li>`)}</ul>`;
}

const PdfButton = ({ slip, kind = '' }) => html`<${Button} kind=${kind} icon="download" onClick=${() => download(`payroll/payslips/${slip.id}/pdf`, null, 'slip-gaji.pdf').catch((e) => toast(e.message, 'error'))}>Unduh slip (PDF)<//>`;

function SlipSheet({ slip: p, onClose }) {
  const [view, setView] = useState(null);
  return html`<${Sheet} title="Slip gaji" onClose=${onClose} guard=${false} footer=${html`<${PdfButton} slip=${p} kind="primary" />`}>
    <div class="stack">
      <div class="between"><span class="subtle">${period(p)}</span><${PayBadge} status=${p.pay_status} /></div>
      <${Stats} s=${p.stats} />
      <${Lines} lines=${p.lines} />
      <div class="pay-total"><span>Gaji bersih</span><b>${rupiah(p.net)}</b></div>
      <${Payments} items=${p.payments.filter((x) => !x.reversed_at)} onView=${setView} />
    </div>
    ${view ? html`<${PhotoViewer} src=${view} title="Bukti pembayaran" onClose=${() => setView(null)} />` : null}
  <//>`;
}

export function MyPay() {
  const { data, error, loading, reload } = useApi('payroll/mine');
  const [open, setOpen] = useState(null);
  if (loading && !data) return html`<${Loading} rows=${4} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const est = data.estimate;
  return html`<div class="stack">
    <${PageHead} title="Gaji Saya" subtitle="Hanya Anda dan pengelola yang bisa melihat ini" />
    ${est.configured ? html`<section class="card card-pad stack-sm">
      <span class="subtle">Perkiraan gaji ${period(est)}</span>
      <div class="big-number">${rupiah(est.net)}</div>
      <${Stats} s=${est.stats} />
      <details class="subtle"><summary>Lihat rincian</summary><${Lines} lines=${est.lines} /><p>Dihitung dari absensi sampai hari ini. Jumlah resmi ada di slip gaji.</p></details>
    </section>` : html`<${Alert} kind="info">Aturan gaji Anda belum diatur oleh Admin.<//>`}
    <section class="card">
      <div class="card-head"><h2>Slip gaji</h2></div>
      ${data.payslips.length === 0 ? html`<${Empty} icon="receipt" title="Belum ada slip gaji">Slip muncul di sini setelah Admin mengesahkan gaji.<//>` : html`<ul class="list">
        ${data.payslips.map((p) => html`<li key=${p.id}><button class="list-item" onClick=${() => setOpen(p)}>
          <div class="grow"><div class="title">${period(p)}</div>
            <div class="row-wrap" style="margin-top:3px"><b class="amount">${rupiah(p.net)}</b><${PayBadge} status=${p.pay_status} /></div></div>
          <${Icon} name="chevR" class="chev" /></button></li>`)}
      </ul>`}
    </section>
    ${open ? html`<${SlipSheet} slip=${open} onClose=${() => setOpen(null)} />` : null}
  </div>`;
}

// ------------------------------------------------------------------ Admin: payroll runs

function NewRunSheet({ onClose, onDone }) {
  const first = todayLocal().slice(0, 8) + '01';
  const [f, setF] = useState({ period_start: addDays(first, -1).slice(0, 8) + '01', period_end: addDays(first, -1), note: '' });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      const r = await api('payroll/runs', { method: 'POST', body: { ...f, note: f.note.trim() || null } });
      onDone(r);
    } catch (e) { setErr(e); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title="Hitung gaji" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${go}>Hitung<//>`}>
    <div class="stack">
      <div class="grid-2">
        <${Field} label="Dari tanggal" error=${fe.period_start}><${Input} type="date" value=${f.period_start} onInput=${(v) => setF({ ...f, period_start: v })} /><//>
        <${Field} label="Sampai" error=${fe.period_end}><${Input} type="date" value=${f.period_end} onInput=${(v) => setF({ ...f, period_end: v })} /><//>
      </div>
      <${Field} label="Catatan (boleh kosong)"><${Input} value=${f.note} onInput=${(v) => setF({ ...f, note: v })} maxlength="500" /><//>
      <p class="subtle">Gaji dihitung dari absensi. Hasilnya masih draf: bisa diperiksa dan dihitung ulang sebelum disahkan.</p>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

export function PayrollRuns() {
  const [page, setPage] = useState(1);
  const [sheet, setSheet] = useState(false);
  const { data, error, reload } = useApi('payroll/runs', { page });
  return html`<div class="stack">
    <${PageHead} title="Penggajian" actions=${html`<${Button} kind="primary" icon="plus" onClick=${() => setSheet(true)}>Hitung gaji<//>`} />
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="wallet" title="Belum ada periode gaji">Tekan "Hitung gaji" di akhir bulan atau akhir minggu. Pastikan aturan gaji tiap karyawan sudah diisi.<//>` : html`
      <ul class="list card">${data.items.map((r) => html`<li key=${r.id}><a class="list-item top" href=${'#/penggajian/' + r.id}>
        <div class="grow">
          <div class="title">${period(r)}</div>
          <div class="meta">${r.employees} karyawan${Number(r.paid) ? ' · dibayar ' + rupiah(r.paid) : ''}</div>
          <div class="row-wrap" style="margin-top:4px"><b class="amount">${rupiah(r.net)}</b><${RunBadge} status=${r.status} /></div>
        </div><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
    ${sheet ? html`<${NewRunSheet} onClose=${() => setSheet(false)} onDone=${(r) => { setSheet(false); location.hash = '#/penggajian/' + r.id; }} />` : null}
  </div>`;
}

function LineSheet({ slip, onClose, onDone }) {
  const [f, setF] = useState({ kind: 'earning', label: '', amount: '' });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try { await api(`payroll/payslips/${slip.id}/lines`, { method: 'POST', body: f }); onDone(); onClose(); } catch (e) { setErr(e); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title="Tambah bonus atau potongan" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${go}>Tambah<//>`}>
    <div class="stack">
      <p class="muted">Untuk <b>${slip.employee_name}</b></p>
      <${Segmented} label="Jenis" value=${f.kind} onChange=${(v) => setF({ ...f, kind: v })} options=${[{ value: 'earning', label: 'Tambahan' }, { value: 'deduction', label: 'Potongan' }]} />
      <${Field} label="Keterangan" error=${fe.label}><${Input} value=${f.label} onInput=${(v) => setF({ ...f, label: v })} maxlength="120" placeholder=${f.kind === 'earning' ? 'Misalnya: Bonus ramai' : 'Misalnya: Kasbon'} /><//>
      <${Field} label="Jumlah uang" error=${fe.amount}><${MoneyInput} value=${f.amount} onInput=${(v) => setF({ ...f, amount: v })} /><//>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

/** Choose a proof of payment (screenshot from the gallery or a photo). The whole picture is kept, no crop. */
function ProofPick({ onPick, onState, busy }) {
  return html`<${PhotoPick} camera crop=${false} alt="Bukti pembayaran" empty="receipt" hint="Foto struk atau tangkapan layar transfer" disabled=${busy} onState=${onState}
    upload=${async (file, net) => { onPick((await sendStaged('payment_proof', file, net)).id); }} remove=${async () => { onPick(null); }} />`;
}

function PaymentSheet({ slip, onClose, onDone }) {
  const remaining = Math.max(0, Number(slip.net) - Number(slip.paid_amount));
  const [f, setF] = useState({ amount: String(Math.round(remaining)), paid_on: todayLocal(), method: 'Transfer', note: '' });
  const [photo, setPhoto] = useState(null);
  const [sending, setSending] = useState(null);
  const [key] = useState(uid());
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(`payroll/payslips/${slip.id}/payments`, { method: 'POST', body: { ...f, note: f.note.trim() || null, idempotency_key: key, photo_id: photo } });
      toast('Pembayaran tercatat.', 'success');
      onDone();
      onClose();
    } catch (e) { setErr(e); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title="Catat pembayaran" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${sending === 'sending' || sending === 'failed'} onClick=${go}>${sending === 'sending' ? 'Menunggu foto…' : 'Simpan'}<//>`}>
    <div class="stack">
      <p class="muted"><b>${slip.employee_name}</b> · belum dibayar ${rupiah(remaining)}</p>
      <${Field} label="Jumlah dibayar" error=${fe.amount}><${MoneyInput} value=${f.amount} onInput=${(v) => setF({ ...f, amount: v })} /><//>
      <div class="grid-2">
        <${Field} label="Tanggal" error=${fe.paid_on}><${Input} type="date" value=${f.paid_on} onInput=${(v) => setF({ ...f, paid_on: v })} /><//>
        <${Field} label="Cara bayar" error=${fe.method}><${Select} value=${f.method} onChange=${(v) => setF({ ...f, method: v })} options=${['Transfer', 'Tunai', 'Lainnya'].map((x) => ({ value: x, label: x }))} /><//>
      </div>
      <div class="field"><label>Bukti pembayaran</label><${ProofPick} onPick=${setPhoto} onState=${setSending} busy=${busy} />${fe.file ? html`<div class="error">${fe.file}</div>` : null}</div>
      <${Field} label="Catatan (boleh kosong)"><${Input} value=${f.note} onInput=${(v) => setF({ ...f, note: v })} maxlength="255" /><//>
      <p class="subtle">Karyawan bisa melihat bukti ini di slipnya. Uang keluar di Cashflow dicatat sendiri.</p>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

function ProofSheet({ pay, onClose, onDone }) {
  const [photo, setPhoto] = useState(null);
  const [sending, setSending] = useState(null);
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true);
    try { await api(`payroll/payments/${pay.id}/proof`, { method: 'POST', body: { photo_id: photo } }); toast('Bukti pembayaran tersimpan.', 'success'); onDone(); onClose(); } catch (e) { toast(e.message, 'error'); setBusy(false); }
  };
  return html`<${Sheet} title=${pay.proof_photo ? 'Ganti bukti pembayaran' : 'Tambah bukti pembayaran'} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" disabled=${!photo || sending === 'sending'} loading=${busy} onClick=${go}>${sending === 'sending' ? 'Menunggu foto…' : 'Simpan'}<//>`}>
    <div class="stack"><p class="muted">${rupiah(pay.amount)} · ${dateOnly(pay.paid_on)} · ${pay.method}</p><${ProofPick} onPick=${setPhoto} onState=${setSending} busy=${busy} /></div>
  <//>`;
}

/** One employee's slip in a run: rows, extra lines (draft) or payments (final). */
function RunSlipSheet({ slip: p, draft, onClose, reload }) {
  const [sheet, setSheet] = useState(null);
  const [view, setView] = useState(null);
  const manual = p.lines.filter((l) => l.is_manual);
  const removeLine = async (l) => { try { await api('payroll/lines/' + l.id, { method: 'DELETE' }); toast('Baris dihapus.', 'success'); await reload(); } catch (e) { toast(e.message, 'error'); } };
  const foot = draft ? html`<${Button} icon="plus" onClick=${() => setSheet({ t: 'line' })}>Bonus / potongan<//>`
    : html`<${PdfButton} slip=${p} />${p.pay_status !== 'paid' ? html`<${Button} kind="primary" icon="cash" onClick=${() => setSheet({ t: 'pay' })}>Catat bayar<//>` : null}`;
  return html`<${Sheet} title=${p.employee_name} onClose=${onClose} guard=${false} footer=${foot}>
    <div class="stack">
      <div class="between"><span class="subtle">${p.pay_type_label}</span>${draft ? null : html`<${PayBadge} status=${p.pay_status} />`}</div>
      <${Stats} s=${p.stats} />
      <${Lines} lines=${p.lines} />
      ${draft && manual.length ? html`<div class="row-wrap">${manual.map((l) => html`<${Button} size="sm" kind="ghost" icon="trash" onClick=${() => removeLine(l)}>Hapus ${l.label}<//>`)}</div>` : null}
      <div class="pay-total"><span>Gaji bersih</span><b>${rupiah(p.net)}</b></div>
      ${draft ? null : html`<${Payments} items=${p.payments} onView=${setView} action=${(x) => html`<div class="row-wrap" style="gap:2px 14px">
        <button type="button" class="link" onClick=${() => setSheet({ t: 'proof', pay: x })}>${x.proof_photo ? 'Ganti bukti' : 'Tambah bukti'}</button>
        <button type="button" class="link" onClick=${() => setSheet({ t: 'reverse', pay: x })}>Batalkan</button></div>`} />`}
    </div>
    ${sheet?.t === 'line' ? html`<${LineSheet} slip=${p} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
    ${sheet?.t === 'pay' ? html`<${PaymentSheet} slip=${p} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
    ${sheet?.t === 'proof' ? html`<${ProofSheet} pay=${sheet.pay} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
    ${sheet?.t === 'reverse' ? html`<${ConfirmSheet} title="Batalkan pembayaran?" message=${'Pembayaran ' + rupiah(sheet.pay.amount) + ' ditandai batal. Datanya tetap tersimpan.'} reason reasonRequired kind="danger" confirmLabel="Batalkan pembayaran"
      onClose=${() => setSheet(null)} onConfirm=${async (reason) => { await api(`payroll/payments/${sheet.pay.id}/reverse`, { method: 'POST', body: { reason } }); reload(); }} />` : null}
    ${view ? html`<${PhotoViewer} src=${view} title="Bukti pembayaran" onClose=${() => setView(null)} />` : null}
  <//>`;
}

export function PayrollRun({ params }) {
  const { data, error, loading, reload } = useApi('payroll/runs/' + params.id);
  const [open, setOpen] = useState(null);
  const [sheet, setSheet] = useState(null);
  if (loading && !data) return html`<${Loading} rows=${5} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const draft = data.status === 'draft';
  const slip = open ? data.payslips.find((p) => p.id === open) : null;
  const recompute = async () => { try { await api(`payroll/runs/${data.id}/recompute`, { method: 'POST' }); toast('Sudah dihitung ulang.', 'success'); await reload(); } catch (e) { toast(e.message, 'error'); } };
  return html`<div class="stack">
    <${PageHead} back="#/penggajian" title=${period(data)} subtitle=${data.number} actions=${html`<${RunBadge} status=${data.status} />`} />
    <p class="sum-line">Total gaji <b>${rupiah(data.totals.net)}</b>${draft ? '' : html` · sudah dibayar <b>${rupiah(data.totals.paid)}</b>`}</p>
    ${draft ? html`<${Alert} kind="warning">Masih draf. Periksa dulu, lalu tekan "Sahkan" supaya karyawan bisa melihat slipnya.<//>` : null}
    ${data.open_sessions.length ? html`<${Alert} kind="danger"><b>Belum bisa disahkan: ${data.open_sessions.length} sesi kerja belum ditutup.</b>
      <ul class="plain-list">${data.open_sessions.map((o) => html`<li>${o.employee_name}, ${dateOnly(o.work_date)}</li>`)}</ul>Selesaikan tutup toko dan absen pulangnya, atau tutup di menu <a href="#/absensi"><b>Absensi</b></a>, lalu hitung ulang.<//>` : null}
    <ul class="list card">
      ${data.payslips.map((p) => html`<li key=${p.id}><button class="list-item" onClick=${() => setOpen(p.id)}>
        <div class="grow"><div class="title">${p.employee_name}</div>
          <div class="meta">${p.stats.open_days ? p.stats.open_days + ' hari belum ditutup · ' : ''}${p.stats.days_present} hari hadir${p.stats.late_count ? ' · ' + p.stats.late_count + '× terlambat' : ''}</div>
          <div class="row-wrap" style="margin-top:3px"><b class="amount">${rupiah(p.net)}</b>${draft ? null : html`<${PayBadge} status=${p.pay_status} />`}</div></div>
        <${Icon} name="chevR" class="chev" /></button></li>`)}
    </ul>
    ${draft ? html`<div class="sticky-foot"><div class="row" style="gap:8px">
      <${MoreMenu} items=${[{ label: 'Hitung ulang dari absensi', icon: 'refresh', onClick: recompute }, { label: 'Hapus draf ini', icon: 'trash', danger: true, onClick: () => setSheet('delete') }]} />
      <${Button} kind="primary" class="grow" icon="check" disabled=${data.open_sessions.length > 0} onClick=${() => setSheet('final')}>Sahkan gaji<//>
    </div></div>` : null}
    ${slip ? html`<${RunSlipSheet} slip=${slip} draft=${draft} onClose=${() => setOpen(null)} reload=${reload} />` : null}
    ${sheet === 'final' ? html`<${ConfirmSheet} title="Sahkan gaji?" message="Setelah disahkan, angkanya tidak bisa diubah dan slip tampil ke karyawan. Pembayaran dicatat setelahnya." confirmLabel="Sahkan"
      onClose=${() => setSheet(null)} onConfirm=${async () => { await api(`payroll/runs/${data.id}/finalize`, { method: 'POST' }); toast('Gaji disahkan.', 'success'); reload(); }} />` : null}
    ${sheet === 'delete' ? html`<${ConfirmSheet} title="Hapus draf gaji?" message="Absensi tidak ikut terhapus. Gaji bisa dihitung lagi kapan saja." kind="danger" confirmLabel="Hapus" onClose=${() => setSheet(null)}
      onConfirm=${async () => { await api(`payroll/runs/${data.id}`, { method: 'DELETE' }); location.hash = '#/penggajian'; }} />` : null}
  </div>`;
}
