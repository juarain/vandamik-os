// Shared pieces of VAN DAMIK KARYAWAN: labels, status badges, the day's task list, date ranges, photos.
import { html, useState, session, api, uid, timeOnly, dateOnly, todayLocal, addDays, serverNow, outletTz } from './lib.js';
import { Icon, Button, Badge, Photo, Select, Input, Field } from './ui.js';
import { addUpload } from './upload.js';
import { MobileOnly } from './device.js';

export const DAYS = ['', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
export const DAYS_SHORT = ['', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

export const PAY_TYPES = { none: 'Belum diatur', monthly: 'Bulanan', daily: 'Harian', hourly: 'Per jam' };
export const ABSENCE_KINDS = { permit: 'Izin', sick: 'Sakit', leave: 'Cuti', other: 'Lainnya' };
export const REPORT_KINDS = { opening: 'Laporan Buka Toko', closing: 'Laporan Tutup Toko' };

/** 135 → "2 jam 15 mnt" */
export function minutes(m) {
  const n = Math.max(0, Math.round(Number(m) || 0));
  const h = Math.floor(n / 60);
  const r = n % 60;
  if (!h) return r + ' mnt';
  return h + ' jam' + (r ? ' ' + r + ' mnt' : '');
}

/** Weekday (1 = Senin … 7 = Minggu) of a local business date "YYYY-MM-DD". */
export function weekday(date) {
  const [y, m, d] = date.split('-').map(Number);
  const w = new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay();
  return w === 0 ? 7 : w;
}

export function longDate(date) {
  if (!date) return '—';
  return DAYS[weekday(date)] + ', ' + dateOnly(date);
}

export function ArrivalBadge({ a }) {
  if (!a) return html`<${Badge}>Belum absen<//>`;
  if (a.status_in === 'late') return html`<${Badge} kind="warning">Terlambat ${minutes(a.late_minutes)}<//>`;
  if (a.status_in === 'unscheduled') return html`<${Badge} kind="info">Di luar jadwal<//>`;
  return html`<${Badge} kind="success">Tepat waktu<//>`;
}

const TONES = { neutral: '', info: 'info', warning: 'warning', success: 'success', danger: 'danger' };
export function FlowBadge({ status }) {
  if (!status) return null;
  return html`<${Badge} kind=${TONES[status.tone] ?? ''}>${status.label}<//>`;
}

const REPORT = { locked: ['', 'Belum dibuka'], new: ['', 'Belum dimulai'], draft: ['warning', 'Sedang diisi'], submitted: ['success', 'Terkirim'] };
export function ReportBadge({ status }) {
  const [k, l] = REPORT[status || 'new'] || REPORT.new;
  return html`<${Badge} kind=${k}>${l}<//>`;
}

const STOCK = { new: ['', 'Belum'], draft: ['warning', 'Sedang diisi'], submitted: ['info', 'Menunggu diperiksa'], approved: ['success', 'Disetujui'], rejected: ['danger', 'Dihitung ulang'] };
export function StockCountBadge({ status }) {
  const [k, l] = STOCK[status || 'new'] || STOCK.new;
  return html`<${Badge} kind=${k}>${l}<//>`;
}

const PAY = { unpaid: ['warning', 'Belum dibayar'], partial: ['info', 'Dibayar sebagian'], paid: ['success', 'Lunas'] };
export function PayBadge({ status }) {
  const [k, l] = PAY[status] || PAY.unpaid;
  return html`<${Badge} kind=${k}>${l}<//>`;
}

export function RunBadge({ status }) {
  return status === 'final' ? html`<${Badge} kind="success">Final<//>` : html`<${Badge} kind="warning">Draf<//>`;
}

export function Avatar({ name, photo, size = 40 }) {
  if (photo) return html`<${Photo} src=${photo} class="avatar" alt="" />`;
  return html`<span class="avatar" style=${`width:${size}px;height:${size}px`}>${(name || '?').trim().slice(0, 1).toUpperCase()}</span>`;
}

export function scheduleText(s) {
  if (!s) return '—';
  if (!s.scheduled) return s.source === 'override' ? 'Libur' : 'Tidak ada jadwal';
  return s.start_local + '–' + s.end_local + (s.overnight ? ' (besok)' : '');
}

// ------------------------------------------------------------------ photos

/** Text printed on a photo taken in the app: what, who, when (server time). */
export function photoStamp(...lines) {
  return () => {
    const tz = outletTz();
    const t = serverNow().toLocaleString('id-ID', { timeZone: tz, weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    return [...lines.filter(Boolean), session.me.user.name + ' · ' + t];
  };
}

/** Multipart body for a photo taken with the camera screen. */
export function photoForm(file, info, fields = {}) {
  const form = new FormData();
  for (const [k, v] of Object.entries(fields)) if (v !== null && v !== undefined && v !== '') form.append(k, v);
  if (file) form.append('file', file, file.name || 'foto.jpg');
  if (info) form.append('photo_live', info.live ? '1' : '0');
  return form;
}

/**
 * Sends a photo before the record it belongs to exists; the form only refers to its number afterwards.
 * purpose: 'attendance' | 'checklist_example' | 'payment_proof' (Domain/Photos.php). A photo nobody uses is
 * removed by the server after a day.
 */
export function stagePhoto(purpose, file, info) {
  return addUpload({
    group: purpose, file, hold: false,
    send: (j, net) => api('uploads', { method: 'POST', form: photoForm(file, info, { purpose, upload_key: j.key }), ...net }),
    discard: (r) => api('uploads/' + r.id, { method: 'DELETE' }),
    photo: (r) => r.url,
  });
}
const keys = new WeakMap();
/** The same for a picture field (PhotoPick), which shows the progress itself. */
export function sendStaged(purpose, file, net) {
  if (!keys.has(file)) keys.set(file, uid()); // "Coba lagi" sends the same photo under the same key
  return api('uploads', { method: 'POST', form: photoForm(file, null, { purpose, upload_key: keys.get(file) }), ...net });
}

// ------------------------------------------------------------------ date range as one dropdown

function rangeOf(key) {
  const t = todayLocal();
  const first = t.slice(0, 8) + '01';
  if (key === 'today') return { from: t, to: t };
  if (key === 'month') return { from: first, to: t };
  if (key === 'last_month') return { from: addDays(first, -1).slice(0, 8) + '01', to: addDays(first, -1) };
  if (key === '30') return { from: addDays(t, -29), to: t };
  return { from: addDays(t, -6), to: t };
}

/** [range, control]: "7 hari terakhir" etc.; the two date fields only appear for "Pilih tanggal". */
export function useRange(initial = '7', onChange) {
  const [key, setKey] = useState(initial);
  const [range, setRange] = useState(rangeOf(initial));
  const put = (r) => { setRange(r); onChange?.(); };
  const control = html`<div class="stack-sm">
    <${Select} aria-label="Rentang tanggal" value=${key} onChange=${(k) => { setKey(k); if (k !== 'custom') put(rangeOf(k)); }} options=${[
      { value: 'today', label: 'Hari ini' }, { value: '7', label: '7 hari terakhir' }, { value: '30', label: '30 hari terakhir' },
      { value: 'month', label: 'Bulan ini' }, { value: 'last_month', label: 'Bulan lalu' }, { value: 'custom', label: 'Pilih tanggal…' },
    ]} />
    ${key === 'custom' ? html`<div class="toolbar-row">
      <${Field} label="Dari"><${Input} type="date" value=${range.from} max=${range.to} onInput=${(v) => v && put({ ...range, from: v })} /><//>
      <${Field} label="Sampai"><${Input} type="date" value=${range.to} min=${range.from} onInput=${(v) => v && put({ ...range, to: v })} /><//>
    </div>` : null}
  </div>`;
  return [range, control];
}

// ------------------------------------------------------------------ the steps of the day

const STEP_WORD = { done: 'Selesai', current: 'Kerjakan sekarang', blocked: 'Menunggu langkah sebelumnya', skipped: 'Tidak dikerjakan' };
const TITLES = { opening: 'Buka toko', closing: 'Tutup toko' };

/** What is known about a step, in one short line. */
function stepText(s) {
  const d = s.detail;
  if (s.key === 'clock_in') return d ? `Pukul ${timeOnly(d.at)}` + (d.status_in === 'late' ? ` · terlambat ${minutes(d.late_minutes)}` : '') : 'Dengan foto wajah';
  if (s.key === 'open_cashier') return d ? `Dibuka ${d.by ? d.by + ' ' : ''}${timeOnly(d.at)}` : s.done ? 'Tanpa kasir, dengan izin Admin' : 'Di aplikasi Kasir';
  if (s.key === 'close_cashier') return d ? `Ditutup ${timeOnly(d.at)}` : s.done ? 'Tidak ada kasir yang terbuka' : 'Hitung uang dan tutup shift di aplikasi Kasir';
  if (s.key === 'clock_out') return d ? `Pukul ${timeOnly(d.at)} · kerja ${minutes(d.worked_minutes)}` + (d.overtime_minutes ? ` · lembur ${minutes(d.overtime_minutes)}` : '') + (d.by_admin ? ' · dicatat Admin' : '') : 'Dengan foto wajah';
  if (s.nothing_to_do && !s.stock) return 'Tidak ada tugas hari ini';
  const left = s.stock && !s.stock.done ? (s.stock.status === 'rejected' ? 'stok diminta hitung ulang' : `${s.stock.items_due} bahan perlu dihitung`) : null;
  const report = d?.status === 'submitted' ? `Dikirim ${d.submitted_by_name || ''} ${timeOnly(d.submitted_at)}` : d?.status === 'draft' ? `Mulai diisi ${d.created_by_name || ''}` : s.nothing_to_do ? null : 'Isi semua tugas dan fotonya';
  return [report, left].filter(Boolean).join(' · ');
}

/** The buttons of the step that can be done now. */
function stepActions(s, flow, onClock) {
  if ((s.key === 'clock_in' || s.key === 'clock_out') && !session.device) return html`<${MobileOnly} />`;
  if (s.key === 'clock_in') return html`<${Button} kind="primary" size="lg" block icon="login" disabled=${!flow.can.clock_in} onClick=${() => { onClock('in'); }}>Absen Masuk<//>`;
  if (s.key === 'clock_out') return html`<${Button} kind="primary" size="lg" block icon="logout" disabled=${!flow.can.clock_out} onClick=${() => { onClock('out'); }}>Absen Pulang<//>`;
  if (s.key === 'open_cashier' || s.key === 'close_cashier') {
    const url = session.config?.pos_url;
    return url ? html`<a class="btn btn-primary btn-lg btn-block" href=${url}><${Icon} name="store" />${s.key === 'open_cashier' ? 'Buka Kasir' : 'Tutup Kasir'}</a>` : null;
  }
  const kind = s.phase;
  const stock = s.stock && !s.stock.done && session.config?.stock_url ? session.config.stock_url + '/#/hitung' : null;
  const locked = (s.blockers || []).length > 0;
  return html`${stock ? html`<a class=${'btn btn-lg btn-block' + (s.report_done ? ' btn-primary' : '')} href=${stock}><${Icon} name="box" />Hitung stok</a>` : null}
    ${s.report_done || (s.done && !stock) || locked ? null : html`<a class="btn btn-primary btn-lg btn-block" href=${'#/laporan/' + kind}><${Icon} name="clipboard" />${s.doing ? 'Lanjutkan laporan' : 'Isi laporan'}</a>`}`;
}

/** Why the current step cannot be done yet. */
function stepReasons(s, flow) {
  if (s.key === 'clock_in') return !flow.can.clock_in && flow.clock_in_window?.message ? [flow.clock_in_window.message] : [];
  if (s.key === 'clock_out') return (flow.blockers?.clock_out || []).map((b) => b.message);
  if (s.key === 'open_cashier') return (flow.blockers?.open_cashier || []).map((b) => b.message);
  const note = s.stock?.status === 'rejected' && s.stock.review_note ? ['Catatan Admin: ' + s.stock.review_note] : [];
  return (s.blockers || []).map((b) => b.message).concat(note);
}

/**
 * The steps of opening or closing the store, in their fixed order. Only the step that can be done now has a
 * button; "onClock" opens the attendance screen. Without it (Admin) the list is for reading only.
 */
export function StepList({ phase, steps, flow, onClock, bare }) {
  const done = steps.filter((s) => s.state === 'done').length;
  const now = steps.find((s) => s.state === 'current');
  const word = now ? `Langkah ${now.no} dari ${now.total}` : done === steps.length ? 'Selesai' : `${done} dari ${steps.length} selesai`;
  return html`<div>
    ${bare ? null : html`<div class="card-head"><h2>${TITLES[phase]}</h2><${Badge} kind=${done === steps.length ? 'success' : now ? 'warning' : ''}>${word}<//></div>`}
    <ol class="jobs">
      ${steps.map((s) => {
        const active = onClock && (s.state === 'current' || (s.key === 'clock_out' && flow.can.clock_out));
        const why = active ? stepReasons(s, flow) : [];
        return html`<li class=${'job ' + s.state + (active ? ' next' : '')} key=${s.key} aria-current=${active ? 'step' : undefined}>
          <span class="dot" role="img" aria-label=${STEP_WORD[s.state]}>${s.state === 'done' ? html`<${Icon} name="check" />` : s.state === 'skipped' ? html`<${Icon} name="minus" />` : s.no}</span>
          <span class="grow"><b>${s.label}</b><small>${stepText(s)}</small></span>
          ${active ? html`<div class="job-act">${why.length ? html`<div class="blockers">${why.length === 1 ? why[0] : html`<b>Selesaikan dulu:</b><ul>${why.map((w) => html`<li>${w}</li>`)}</ul>`}</div>` : null}${stepActions(s, flow, onClock)}</div>` : null}
        </li>`;
      })}
    </ol>
  </div>`;
}

/** Small row of coloured bars for the admin list. */
export function StepDots({ steps }) {
  return html`<span class="step-dots" aria-label="Progres">
    ${steps.map((s) => html`<span class=${'sd ' + s.state} title=${s.label + ': ' + STEP_WORD[s.state]} />`)}
  </span>`;
}
