// Attendance history: own (employee) or everyone with filters and corrections (Admin).
import { html, useState, useApi, api, toast, can, session, timeOnly, outletTz } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Field, Textarea, Input, Select, Badge, PageHead, Sheet, Pager, PhotoViewer, outletLabel } from '../ui.js';
import { ArrivalBadge, minutes, longDate, useRange } from '../hr.js';
import { Evidence } from './today.js';
import { MobileOnly } from '../device.js';

/** "2026-12-11 01:05:00" (UTC) → "2026-12-11T09:05" in the business timezone, for datetime-local inputs. */
function toLocalInput(utc) {
  if (!utc) return '';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: outletTz(), year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d).map((p) => [p.type, p.value]));
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

/** Admin actions — always with a reason, recorded as an override (who, when, why, before/after). */
export function AttendanceAdminSheet({ mode, row, employees, onClose, onDone }) {
  const [f, setF] = useState({
    employee_id: row?.employee_id || '',
    clock_in_at: mode === 'edit' ? toLocalInput(row.clock_in_at) : '',
    clock_out_at: mode === 'edit' ? toLocalInput(row.clock_out_at) : '',
    reason: '',
  });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const title = { in: 'Catat absen masuk', out: 'Tutup absensi', edit: 'Koreksi jam' }[mode];
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      if (mode === 'in') await api('attendance/admin-clock-in', { method: 'POST', body: { employee_id: Number(f.employee_id) || null, clock_in_at: f.clock_in_at || null, reason: f.reason } });
      if (mode === 'out') await api(`attendance/${row.id}/admin-clock-out`, { method: 'POST', body: { clock_out_at: f.clock_out_at || null, reason: f.reason } });
      if (mode === 'edit') {
        const body = { reason: f.reason };
        if (f.clock_in_at !== toLocalInput(row.clock_in_at)) body.clock_in_at = f.clock_in_at;
        if (row.clock_out_at && f.clock_out_at !== toLocalInput(row.clock_out_at)) body.clock_out_at = f.clock_out_at;
        await api(`attendance/${row.id}/edit`, { method: 'POST', body });
      }
      toast('Tersimpan dan tercatat di riwayat.', 'success');
      onDone();
      onClose();
    } catch (e) { setErr(e); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title=${title} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${go}>Simpan<//>`}>
    <div class="stack">
      ${mode === 'in' ? html`<${Field} label="Karyawan" error=${fe.employee_id}><${Select} value=${f.employee_id} onChange=${(v) => setF({ ...f, employee_id: v })} placeholder="Pilih karyawan"
        options=${(employees || []).map((e) => ({ value: e.id, label: e.full_name }))} /><//>` : html`<p><b>${row.employee_name}</b> · ${longDate(row.work_date)}</p>`}
      ${mode !== 'out' ? html`<${Field} label="Jam masuk" hint=${mode === 'in' ? 'Kosongkan untuk memakai jam sekarang' : ''} error=${fe.clock_in_at}>
        <${Input} type="datetime-local" value=${f.clock_in_at} onInput=${(v) => setF({ ...f, clock_in_at: v })} /><//>` : null}
      ${mode === 'out' || (mode === 'edit' && row.clock_out_at) ? html`<${Field} label="Jam pulang" hint=${mode === 'out' ? 'Kosongkan untuk memakai jam sekarang' : ''} error=${fe.clock_out_at}>
        <${Input} type="datetime-local" value=${f.clock_out_at} onInput=${(v) => setF({ ...f, clock_out_at: v })} /><//>` : null}
      <${Field} label="Alasan (wajib)" error=${fe.reason}><${Textarea} value=${f.reason} onInput=${(v) => setF({ ...f, reason: v })} maxlength="500" placeholder="Misalnya: HP karyawan mati, lupa absen pulang" /><//>
      <p class="subtle">Perubahan ini dicatat atas nama Anda beserta kondisi sebelum dan sesudahnya.</p>
      ${err && !err.fields ? html`<div class="alert alert-danger"><${Icon} name="alert" /><div class="grow">${err.message}</div></div>` : null}
    </div>
  <//>`;
}

/** One day of one employee: selfies, place, notes. Admin corrects it from here. */
function AttendanceDetail({ row: r, onClose, onAction }) {
  const [view, setView] = useState(null);
  const show = (src, title) => setView({ src, title });
  return html`<${Sheet} title=${longDate(r.work_date)} onClose=${onClose} guard=${false} footer=${can('override') ? html`
      ${r.status === 'open' ? html`<${Button} icon="logout" onClick=${() => onAction('out', r)}>Tutup absensi<//>` : null}
      <${Button} icon="edit" onClick=${() => onAction('edit', r)}>Koreksi jam<//>` : null}>
    <div class="stack">
      ${r.employee_name ? html`<b>${r.employee_name}</b>` : null}
      <${Evidence} label="Masuk" at=${r.clock_in_at} e=${r.in} source=${r.clock_in_source} note=${r.note_in} onView=${show} />
      <${Evidence} label="Pulang" at=${r.clock_out_at} e=${r.out} source=${r.clock_out_source} note=${r.note_out} onView=${show} />
      <dl class="kv">
        ${r.outlet_name ? html`<dt>Cabang</dt><dd>${r.outlet_name}</dd>` : null}
        <dt>Kedatangan</dt><dd><${ArrivalBadge} a=${r} /></dd>
        <dt>Jam kerja</dt><dd>${r.worked_minutes !== null ? minutes(r.worked_minutes) : 'Belum absen pulang'}</dd>
        ${r.overtime_minutes ? html`<dt>Lembur</dt><dd>${minutes(r.overtime_minutes)}</dd>` : null}
      </dl>
    </div>
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  <//>`;
}

/** Employees see their attendance on a phone or tablet only; the Admin's overview works everywhere. */
export function AttendanceList({ query }) {
  if (!can('hr.view') && !session.device) return html`<div class="stack"><${PageHead} title="Absensi Saya" /><${MobileOnly} page /></div>`;
  return html`<${AttendanceTable} query=${query} />`;
}

function AttendanceTable({ query }) {
  const admin = can('hr.view');
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('7', () => setPage(1));
  const [emp, setEmp] = useState(query.employee_id || '');
  const [status, setStatus] = useState('');
  const [sheet, setSheet] = useState(null);
  const [detail, setDetail] = useState(null);
  const { data, error, reload } = useApi('attendance', { ...range, employee_id: emp, status, page });
  const emps = useApi(admin ? 'employees' : null, { status: 'active' });
  const s = data?.summary;
  return html`<div class="stack">
    <${PageHead} title=${admin ? 'Absensi' : 'Absensi Saya'}
      actions=${can('override') ? html`<${Button} icon="plus" onClick=${() => setSheet({ mode: 'in' })}>Absen manual<//>` : null} />
    <div class="filters">
      ${rangeSelect}
      ${admin ? html`<${Select} aria-label="Karyawan" value=${emp} onChange=${(v) => { setEmp(v); setPage(1); }} placeholder="Semua karyawan" options=${(emps.data?.items || []).map((e) => ({ value: e.id, label: e.full_name }))} />` : null}
      <${Select} aria-label="Status" value=${status} onChange=${(v) => { setStatus(v); setPage(1); }} placeholder="Semua status" options=${[{ value: 'late', label: 'Terlambat' }, { value: 'on_time', label: 'Tepat waktu' }, { value: 'open', label: 'Belum absen pulang' }, { value: 'unscheduled', label: 'Di luar jadwal' }]} />
    </div>
    ${s && data.total ? html`<p class="sum-line"><b>${s.days}</b> hari hadir · kerja <b>${minutes(s.worked_minutes)}</b>${s.late_count ? html` · <b class="minus">${s.late_count}× terlambat</b>` : null}${s.overtime_minutes ? html` · lembur <b>${minutes(s.overtime_minutes)}</b>` : null}</p>` : null}
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="clock" title="Tidak ada absensi">Coba ganti rentang tanggal.<//>` : html`
      <ul class="list card">${data.items.map((r) => html`<li key=${r.id}><button class="list-item top" onClick=${() => setDetail(r)}>
        <div class="grow">
          <div class="title">${admin ? r.employee_name : longDate(r.work_date)}</div>
          <div class="meta">${[admin ? longDate(r.work_date) : null, outletLabel(r.outlet_name)].filter(Boolean).map((x) => x + ' · ')}Masuk ${timeOnly(r.clock_in_at)} · Pulang ${r.clock_out_at ? timeOnly(r.clock_out_at) : 'belum'}${r.worked_minutes !== null ? ' · ' + minutes(r.worked_minutes) : ''}</div>
          <div class="row-wrap" style="margin-top:4px;gap:6px"><${ArrivalBadge} a=${r} />${r.overtime_minutes ? html`<${Badge} kind="info">Lembur ${minutes(r.overtime_minutes)}<//>` : null}${r.clock_in_source === 'admin' || r.clock_out_source === 'admin' ? html`<${Badge} plain>Dicatat Admin<//>` : null}</div>
        </div><${Icon} name="chevR" class="chev" /></button></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
    ${detail ? html`<${AttendanceDetail} row=${detail} onClose=${() => setDetail(null)} onAction=${(mode, row) => { setDetail(null); setSheet({ mode, row }); }} />` : null}
    ${sheet ? html`<${AttendanceAdminSheet} mode=${sheet.mode} row=${sheet.row} employees=${emps.data?.items} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
  </div>`;
}
