// Admin: dashboard of the day, permissions & corrections, activity, rules (incl. store location).
import { html, useState, useEffect, useApi, api, toast, can, session, timeOnly, dateTime, rupiah, todayLocal, relative, outlet, allOutlets } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Input, Textarea, Select, Switch, Badge, PageHead, Sheet, Pager, SubNav, PhotoViewer, ChooseOutlet, outletLabel } from '../ui.js';
import { Fold } from '../kit.js';
import { StepDots, StepList, FlowBadge, ArrivalBadge, StockCountBadge, Avatar, minutes, longDate, scheduleText, useRange } from '../hr.js';
import { AttendanceAdminSheet } from './attendance.js';
import { Evidence } from './today.js';

// ------------------------------------------------------------------ dashboard

const ALLOW = [
  { value: 'attendance_exception', label: 'Absen di luar lokasi atau di luar jam kerja' },
  { value: 'report_without_cashier', label: 'Isi laporan buka toko tanpa buka kasir' },
  { value: 'report_incomplete', label: 'Kirim laporan yang belum lengkap' },
  { value: 'closing_early', label: 'Mulai tutup toko sebelum jamnya' },
  { value: 'clock_out', label: 'Absen pulang walau tugas belum selesai' },
  { value: 'new_session', label: 'Absen masuk lagi walau sesi sebelumnya belum ditutup' },
];

function OverrideSheet({ employee, date, onClose, onDone }) {
  const [type, setType] = useState(ALLOW[0].value);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try { await api('overrides', { method: 'POST', body: { employee_id: employee.id, type, reason, work_date: date } }); toast('Izin khusus diberikan.', 'success'); onDone(); onClose(); } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${'Izin khusus untuk ' + employee.full_name.split(' ')[0]} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${go}>Beri izin<//>`}>
    <div class="stack">
      <${Field} label="Izinkan"><${Select} value=${type} onChange=${setType} options=${ALLOW} /><//>
      <${Field} label="Alasan (wajib)" error=${err?.fields?.reason}><${Textarea} value=${reason} onInput=${setReason} maxlength="500" placeholder="Misalnya: GPS HP rusak" /><//>
      <p class="subtle">Hanya berlaku ${longDate(date)} dan dicatat atas nama Anda.</p>
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

function EmployeeDaySheet({ id, date, onClose, onChanged }) {
  const { data, error, reload } = useApi(`admin/employees/${id}/day`, { date });
  const [sheet, setSheet] = useState(null);
  const [view, setView] = useState(null);
  const done = () => { reload(); onChanged(); };
  const show = (src, title) => setView({ src, title });
  const a = data?.flow.attendance;
  const foot = data && can('override') ? html`
    ${!a ? html`<${Button} icon="login" onClick=${() => setSheet('in')}>Catat absen masuk<//>` : a.status === 'open' ? html`<${Button} icon="logout" onClick=${() => setSheet('out')}>Tutup absensi<//>` : html`<${Button} icon="edit" onClick=${() => setSheet('edit')}>Koreksi jam<//>`}
    <${Button} icon="shield" onClick=${() => setSheet('ov')}>Izin khusus<//>` : null;
  return html`<${Sheet} title=${data ? data.employee.full_name : 'Memuat…'} onClose=${onClose} guard=${false} footer=${foot}>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : html`<div class="stack">
      <div class="row-wrap"><span class="subtle">${longDate(date)}${outlet().items.length > 1 ? ' · ' + data.flow.outlet.name : ''} · jadwal ${scheduleText(data.flow.schedule)}</span><${FlowBadge} status=${data.flow.status} /></div>
      ${a ? html`<${Evidence} label="Masuk" at=${a.clock_in_at} e=${a.in} source=${a.clock_in_source} note=${a.note_in} onView=${show} />
        <${Evidence} label="Pulang" at=${a.clock_out_at} e=${a.out} source=${a.clock_out_source} note=${a.note_out} onView=${show} />
        ${a.status === 'open' ? html`<button type="button" class="link-btn" onClick=${() => setSheet('edit')}><${Icon} name="edit" size="16" class="" /> Koreksi jam masuk</button>` : null}` : null}
      <${StepList} phase="opening" steps=${data.flow.opening} flow=${data.flow} />
      <${StepList} phase="closing" steps=${data.flow.closing.steps} flow=${data.flow} />
      ${data.overrides.length ? html`<div class="stack-sm"><div class="section-title">Izin & koreksi Admin</div>
        ${data.overrides.map((o) => html`<div class="line-card"><b>${o.type_label}</b><div class="subtle">${o.created_by_name} · ${timeOnly(o.created_at)}</div><div>${o.reason}</div></div>`)}</div>` : null}
      ${data.activity.length ? html`<details class="subtle"><summary>Aktivitas (${data.activity.length})</summary>
        <ul class="timeline">${data.activity.map((x) => html`<li><b>${x.label}</b> <span class="subtle">· ${x.actor_name} · ${timeOnly(x.created_at)}</span></li>`)}</ul></details>` : null}
    </div>`}
    ${sheet === 'ov' ? html`<${OverrideSheet} employee=${data.employee} date=${date} onClose=${() => setSheet(null)} onDone=${done} />` : null}
    ${sheet === 'in' ? html`<${AttendanceAdminSheet} mode="in" row=${{ employee_id: id }} employees=${[data.employee]} onClose=${() => setSheet(null)} onDone=${done} />` : null}
    ${(sheet === 'out' || sheet === 'edit') ? html`<${AttendanceAdminSheet} mode=${sheet} row=${{ ...a, employee_name: data.employee.full_name }} onClose=${() => setSheet(null)} onDone=${done} />` : null}
    ${view ? html`<${PhotoViewer} src=${view.src} title=${view.title} onClose=${() => setView(null)} />` : null}
  <//>`;
}

function StoreRow({ href, label, badge, meta }) {
  const ext = href && !href.startsWith('#');
  const body = html`<div class="grow"><div class="title">${label}</div>${meta ? html`<div class="meta">${meta}</div>` : null}</div>${badge}${href ? html`<${Icon} name="chevR" class="chev" />` : null}`;
  return html`<li>${href ? html`<a class="list-item" href=${href} target=${ext ? '_self' : undefined}>${body}</a>` : html`<div class="list-item static">${body}</div>`}</li>`;
}

function reportRow(r, label, tasks, past) {
  const none = !r && !tasks;
  return html`<${StoreRow} href=${r ? '#/laporan-detail/' + r.id : null} label=${label} meta=${r?.submitted_by_name ? r.submitted_by_name + ' · ' + timeOnly(r.submitted_at) : r ? 'Dimulai ' + (r.created_by_name || '') : tasks ? tasks + ' tugas terjadwal' : null}
    badge=${r?.status === 'submitted' ? html`<${Badge} kind="success">Terkirim<//>` : none ? html`<${Badge}>Tidak ada jadwal<//>` : past ? html`<${Badge} kind="danger">Terlambat<//>` : r ? html`<${Badge} kind="warning">Sedang diisi<//>` : html`<${Badge}>Belum<//>`} />`;
}

export function AdminDashboard({ query }) {
  const [date, setDate] = useState(query.date || todayLocal());
  const [filter, setFilter] = useState('all');
  const [day, setDay] = useState(null);
  const { data, error, loading, reload } = useApi('admin/overview', { date });
  const rules = useApi(can('settings.manage') ? 'settings' : null);
  useEffect(() => {
    if (!data?.is_today) return undefined;
    const t = setInterval(() => { if (document.visibilityState === 'visible') reload(); }, 60000);
    return () => clearInterval(t);
  }, [data?.is_today, reload]);
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const c = data?.counts;
  const stockUrl = session.config?.stock_url;
  const test = {
    all: () => true,
    not_in: (r) => !r.attendance && r.schedule.scheduled,
    late: (r) => r.attendance?.status_in === 'late',
    on_duty: (r) => r.attendance?.status === 'open',
  };
  const rows = (data?.employees || []).filter(test[filter]);
  const box = (key, n, label, tone = '') => html`<button type="button" class=${(filter === key ? 'on ' : '') + (n ? tone : '')} aria-pressed=${filter === key} onClick=${() => setFilter(key)}><b>${n}</b><span>${label}</span></button>`;
  return html`<div class="stack">
    <${PageHead} title="Dashboard" subtitle=${longDate(date)}
      actions=${html`<${Input} type="date" aria-label="Pilih tanggal" value=${date} max=${todayLocal()} onInput=${(v) => v && setDate(v)} style="width:auto" />`} />
    ${!data ? html`<${Loading} rows=${6} />` : html`
    ${rules.data && !rules.data.values.location_enabled ? html`<${Alert} kind="warning">Absensi belum dikunci ke lokasi toko. <a href="#/pengaturan"><b>Atur lokasi toko</b></a><//>` : null}
    ${data.unfinished.length ? html`<section class="card"><div class="card-head"><h2>Sesi kerja belum ditutup</h2><${Badge} kind="danger">${data.unfinished.length}<//></div>
      <ul class="list">${data.unfinished.map((u) => html`<li key=${u.id}><button class="list-item" onClick=${() => setDay({ id: u.employee_id, date: u.work_date })}>
        <div class="grow"><div class="title">${u.employee_name}</div><div class="meta">${longDate(u.work_date)} · masuk ${timeOnly(u.clock_in_at)}${outletLabel(u.outlet_name) ? ' · ' + u.outlet_name : ''}</div></div><${Icon} name="chevR" class="chev" /></button></li>`)}</ul>
      <div class="card-foot subtle">Karyawan ini belum bisa absen masuk lagi, dan gajinya belum bisa disahkan, sebelum sesinya ditutup.</div></section>` : null}
    <section class=${'stack-sm' + (loading && !data.is_today ? ' is-reloading' : '')}>
      <div class="nums" role="group" aria-label="Saring karyawan">
        ${box('all', c.employees, 'Semua')}${box('not_in', c.not_in, 'Belum absen', 'bad')}${box('late', c.late, 'Terlambat', 'warn')}${box('on_duty', c.on_duty, 'Bekerja')}
      </div>
      <div class="card">
      ${rows.length === 0 ? html`<${Empty} icon="users" title=${data.employees.length ? 'Tidak ada karyawan di bagian ini' : 'Belum ada karyawan'}>${data.employees.length ? null : html`<a class="btn btn-primary" href="#/karyawan">Tambah karyawan</a>`}<//>` : html`
      <ul class="list">${rows.map((r) => html`<li key=${r.employee.id}><button class="list-item top" onClick=${() => setDay({ id: r.employee.id, date })}>
        <${Avatar} name=${r.employee.full_name} photo=${r.employee.photo} />
        <div class="grow">
          <div class="title">${r.employee.full_name}</div>
          <div class="meta">${outletLabel(r.employee.outlet_name) ? r.employee.outlet_name + ' · ' : ''}Jadwal ${scheduleText(r.schedule)}${r.attendance ? ' · masuk ' + timeOnly(r.attendance.clock_in_at) + (r.attendance.clock_out_at ? ' · pulang ' + timeOnly(r.attendance.clock_out_at) : '') : ''}</div>
          <div class="row-wrap" style="margin-top:4px;gap:6px">
            ${r.late_not_in ? html`<${Badge} kind="danger">Lewat jam masuk<//>` : html`<${FlowBadge} status=${r.status} />`}
            ${r.attendance?.status_in === 'late' ? html`<${ArrivalBadge} a=${r.attendance} />` : null}
          </div>
          ${r.attendance ? html`<${StepDots} steps=${r.steps} />` : null}
        </div><${Icon} name="chevR" class="chev" />
      </button></li>`)}</ul>`}
      </div>
      ${c.worked_minutes ? html`<p class="sum-line">Jam kerja semua karyawan: <b>${minutes(c.worked_minutes)}</b></p>` : null}
    </section>

    ${data.stores.map((st) => html`<section class="card" key=${st.outlet_id}>
      <div class="card-head"><h2>${data.stores.length > 1 ? st.outlet_name : data.is_today ? 'Laporan hari ini' : 'Laporan hari itu'}</h2></div>
      <ul class="list">
        ${reportRow(st.opening, 'Buka toko', st.opening_tasks, !data.is_today)}
        <${StoreRow} href=${stockUrl ? stockUrl + (st.stock ? '/#/periksa/hitung/' + st.stock.id : '/#/periksa') : null} label="Hitung stok" meta=${st.stock_items_due ? st.stock_items_due + ' bahan' : null}
          badge=${st.stock_items_due === 0 && !st.stock ? html`<${Badge}>Tidak ada jadwal<//>` : html`<${StockCountBadge} status=${st.stock?.status} />`} />
        ${reportRow(st.closing, 'Tutup toko', st.closing_tasks, !data.is_today)}
      </ul>
    </section>`)}
    <section class="card"><ul class="list">
        <${StoreRow} href=${session.config?.pos_url ? session.config.pos_url + '/#/bo/shift' : null} label="Kasir"
          meta=${data.shifts.pos_available === false ? 'Data kasir belum terbaca' : data.shifts.with_difference ? data.shifts.with_difference + ' shift ada selisih uang' : null}
          badge=${html`<${Badge} kind=${data.shifts.open ? 'info' : data.shifts.closed ? 'success' : ''}>${data.shifts.open ? data.shifts.open + ' buka' : data.shifts.closed ? data.shifts.closed + ' tutup' : 'Belum dibuka'}<//>`} />
        ${data.stock_pending_review ? html`<${StoreRow} href=${stockUrl ? stockUrl + '/#/periksa' : null} label="Hitung stok menunggu diperiksa" badge=${html`<${Badge} kind="info">${data.stock_pending_review}<//>`} />` : null}
        ${data.overrides_today ? html`<${StoreRow} href="#/izin-admin" label="Izin & koreksi Admin" badge=${html`<${Badge} kind="warning">${data.overrides_today}<//>`} />` : null}
    </ul></section>
    ${data.payroll_estimate?.employees ? html`<a class="card list-item" href="#/penggajian"><${Icon} name="wallet" class="icon muted" /><span class="grow"><span class="title" style="display:block">Perkiraan gaji ${rupiah(data.payroll_estimate.net)}</span><span class="meta">${data.payroll_estimate.employees} karyawan · periode berjalan</span></span><${Icon} name="chevR" class="chev" /></a>` : null}
    <${Fold} icon="file" title="Aktivitas terbaru">
      ${data.activity.length ? html`<ul class="timeline">${data.activity.slice(0, 8).map((a) => html`<li><b>${a.label}</b>${a.target_label ? html` <span class="subtle">· ${a.target_label}</span>` : null}<div class="subtle">${a.actor_name} · ${relative(a.created_at)}</div></li>`)}</ul>
        <a class="link" href="#/aktivitas">Lihat semua</a>` : html`<span class="subtle">Belum ada aktivitas.</span>`}
    <//>`}
    ${day ? html`<${EmployeeDaySheet} id=${day.id} date=${day.date} onClose=${() => setDay(null)} onChanged=${reload} />` : null}
  </div>`;
}

// ------------------------------------------------------------------ activity & overrides

const LogNav = ({ on }) => html`<${SubNav} items=${[{ href: '#/aktivitas', label: 'Semua aktivitas', on: on === 'log' }, { href: '#/izin-admin', label: 'Izin & koreksi', on: on === 'ov', hidden: !can('override') }]} />`;

export function ActivityPage({ query }) {
  const [group, setGroup] = useState(query.group || '');
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('7', () => setPage(1));
  const { data, error, reload } = useApi('activity', { group, ...range, page });
  return html`<div class="stack">
    <${PageHead} title="Riwayat" subtitle="Siapa melakukan apa, dan kapan" />
    <${LogNav} on="log" />
    <div class="filters">${rangeSelect}
      <${Select} aria-label="Jenis aktivitas" value=${group} onChange=${(v) => { setGroup(v); setPage(1); }} placeholder="Semua jenis" options=${Object.entries(data?.groups || {}).map(([value, label]) => ({ value, label }))} /></div>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="shield" title="Tidak ada aktivitas" />` : html`
      <ul class="list card">${data.items.map((a) => html`<li class="list-item static top" key=${a.id}><div class="grow">
        <div class="title">${a.label}${a.target_label ? html` <span class="subtle">· ${a.target_label}</span>` : null}</div>
        <div class="meta">${a.actor_name} · ${dateTime(a.created_at)}</div>
        ${a.context?.reason ? html`<div class="meta">Alasan: ${a.context.reason}</div>` : null}
      </div></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

const FIELD_NAME = { clock_in_at: 'Jam masuk', clock_out_at: 'Jam pulang', status: 'Status', status_in: 'Kedatangan', late_minutes: 'Terlambat (menit)', worked_minutes: 'Jam kerja (menit)', overtime_minutes: 'Lembur (menit)' };
const showState = (v) => {
  if (!v || typeof v !== 'object') return String(v ?? '—');
  return Object.entries(v).filter(([, x]) => x === null || typeof x !== 'object')
    .map(([k, x]) => `${FIELD_NAME[k] || k}: ${x === null ? '—' : /_at$/.test(k) ? dateTime(x) : x}`).join(' · ') || '—';
};

export function OverridesPage() {
  const [page, setPage] = useState(1);
  const [range, rangeSelect] = useRange('30', () => setPage(1));
  const { data, error, reload } = useApi('overrides', { ...range, page });
  return html`<div class="stack">
    <${PageHead} title="Riwayat" subtitle="Semua pengecualian yang dibuat Admin" />
    <${LogNav} on="ov" />
    <div class="filters">${rangeSelect}</div>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="shield" title="Tidak ada izin atau koreksi" />` : html`
      <ul class="list card">${data.items.map((o) => html`<li class="list-item static top" key=${o.id}><div class="grow">
        <div class="title">${o.type_label} · ${o.employee_name}</div>
        <div class="meta">${longDate(o.work_date)} · oleh ${o.created_by_name} · ${dateTime(o.created_at)}</div>
        <div>Alasan: ${o.reason}</div>
        <details class="subtle"><summary>Sebelum dan sesudah</summary><div>Sebelum: ${showState(o.before)}</div><div>Sesudah: ${showState(o.after)}</div></details>
      </div></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

// ------------------------------------------------------------------ rules

/** Finds "lat, lng" in pasted coordinates or a full Google Maps address. */
function parsePoint(text) {
  const t = decodeURIComponent(text.trim().replace(/%(?![0-9a-f]{2})/gi, ''));
  const m = t.match(/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/) || t.match(/[?&](?:q|query|ll|destination)=(-?\d{1,2}\.\d+)\s*,\s*\+?(-?\d{1,3}\.\d+)/) || t.match(/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/) || t.match(/^\(?\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;]\s*(-?\d{1,3}(?:\.\d+)?)\s*\)?$/);
  if (!m || Math.abs(Number(m[1])) > 90 || Math.abs(Number(m[2])) > 180) return null;
  return { lat: Number(m[1]).toFixed(6), lng: Number(m[2]).toFixed(6) };
}

const hereNow = () => new Promise((resolve, reject) => {
  if (!navigator.geolocation) { reject(new Error('Browser ini tidak bisa membaca lokasi.')); return; }
  let best = null;
  let t = null;
  const id = navigator.geolocation.watchPosition((p) => {
    if (!best || p.coords.accuracy < best.coords.accuracy) best = p;
    if (best.coords.accuracy <= 15) end();
  }, (e) => { if (!best) end(new Error(e.code === 1 ? 'Izin lokasi ditolak. Izinkan Lokasi untuk halaman ini di pengaturan browser.' : 'Lokasi belum terbaca. Nyalakan GPS lalu coba di dekat pintu toko.')); }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
  function end(err) {
    clearTimeout(t);
    navigator.geolocation.clearWatch(id);
    if (best) resolve({ lat: best.coords.latitude.toFixed(6), lng: best.coords.longitude.toFixed(6), accuracy: Math.round(best.coords.accuracy) });
    else reject(err || new Error('Lokasi belum terbaca. Nyalakan GPS lalu coba lagi.'));
  }
  t = setTimeout(() => end(), 15000);
});

function LocationFields({ vals, set, fe }) {
  const [paste, setPaste] = useState(null);
  const [acc, setAcc] = useState(null);
  const has = vals.location_lat && vals.location_lng;
  const use = async () => {
    try {
      const p = await hereNow();
      setAcc(p.accuracy);
      set({ location_lat: p.lat, location_lng: p.lng, location_enabled: true });
      toast(p.accuracy > 60 ? `Lokasi terbaca, tetapi kurang tepat (± ${p.accuracy} m). Coba lagi di luar ruangan.` : 'Titik toko diambil dari lokasi Anda. Jangan lupa Simpan.', p.accuracy > 60 ? 'info' : 'success');
    } catch (e) { toast(e.message, 'error'); }
  };
  const apply = () => {
    const p = parsePoint(paste);
    if (!p) { toast('Titik belum ketemu. Di Google Maps: tekan lama titik toko, salin angka koordinatnya, lalu tempel di sini.', 'error'); return; }
    set({ location_lat: p.lat, location_lng: p.lng, location_enabled: true });
    setAcc(null);
    setPaste(null);
  };
  return html`<div class="stack">
    <div class=${'mini-map' + (has ? '' : ' none')}><${Icon} name="pin" /><div class="grow"><b>${has ? 'Titik toko sudah diatur' : 'Titik toko belum diatur'}</b>
      <div class="subtle">${has ? html`${vals.location_lat}, ${vals.location_lng}${acc ? ` (± ${acc} m)` : ''} · <a href=${`https://www.google.com/maps?q=${vals.location_lat},${vals.location_lng}`} target="_blank" rel="noopener noreferrer">lihat di peta</a>` : 'Buka halaman ini di HP saat Anda berada di toko, lalu tekan tombol di bawah.'}</div></div></div>
    <div class="row-wrap">
      <${Button} kind=${has ? '' : 'primary'} icon="pin" onClick=${use}>Pakai lokasi saya sekarang<//>
      ${paste === null ? html`<${Button} kind="ghost" onClick=${() => setPaste('')}>Isi dari Google Maps<//>` : null}
    </div>
    ${paste !== null ? html`<${Field} label="Tempel koordinat atau link Google Maps" hint="Di Google Maps: tekan lama titik toko, lalu salin angka yang muncul, misalnya -5.147665, 119.432732">
      <${Input} value=${paste} onInput=${setPaste} placeholder="-5.147665, 119.432732" /><//>
      <${Button} disabled=${!paste.trim()} onClick=${apply}>Pakai titik ini<//>` : null}
    <${Field} label="Jarak paling jauh dari toko (meter)" hint="Saran 50–150 meter. Di dalam ruangan GPS bisa meleset sampai puluhan meter." error=${fe.location_radius_m}>
      <${Input} inputmode="numeric" value=${vals.location_radius_m} onInput=${(v) => set({ location_radius_m: v.replace(/\D/g, '') })} /><//>
    <${Switch} label="Absen hanya bisa di lokasi toko" hint="Berlaku untuk absen masuk dan pulang" checked=${!!vals.location_enabled} disabled=${!has} onChange=${(v) => set({ location_enabled: v })} />
    ${fe.location_enabled || fe.location_lat || fe.location_lng ? html`<div class="error-line">${fe.location_enabled || fe.location_lat || fe.location_lng}</div>` : null}
  </div>`;
}

export function SettingsPage() {
  const { data, error, reload } = useApi(allOutlets() ? null : 'settings');
  const [vals, setVals] = useState(null);
  const [err, setErr] = useState(null);
  useEffect(() => { if (data) setVals({ ...data.values }); }, [data]);
  if (allOutlets()) return html`<div class="stack"><${PageHead} title="Aturan & Lokasi" /><${ChooseOutlet} what="mengubah aturannya" /></div>`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!data || !vals) return html`<${Loading} />`;
  const set = (patch) => setVals({ ...vals, ...patch });
  const same = (a, b) => String(a ?? '') === String(b ?? '');
  const changed = Object.keys(vals).filter((k) => !same(vals[k], data.values[k]));
  const save = async () => {
    setErr(null);
    const body = {};
    for (const k of changed) {
      const t = data.fields.find((f) => f.key === k)?.type;
      body[k] = t === 'int' ? (vals[k] === '' ? '' : Number(vals[k])) : vals[k];
    }
    try { await api('settings', { method: 'PUT', body }); toast('Aturan tersimpan.', 'success'); await reload(); } catch (x) { setErr(x); toast(x.fields ? Object.values(x.fields)[0] : x.message, 'error'); }
  };
  const fe = err?.fields || {};
  const num = (key, label, hint) => html`<${Field} label=${label} hint=${hint} error=${fe[key]}><${Input} inputmode="numeric" value=${vals[key]} onInput=${(v) => set({ [key]: v.replace(/\D/g, '') })} /><//>`;
  const sw = (key, label, hint) => html`<${Switch} label=${label} hint=${hint} checked=${!!vals[key]} onChange=${(v) => set({ [key]: v })} />`;
  return html`<div class="stack">
    <${PageHead} title="Aturan & Lokasi" subtitle=${outlet().items.length > 1 ? 'Berlaku di ' + outlet().current.name : 'Berlaku untuk semua karyawan'} />
    <section class="card"><div class="card-head"><h2>Lokasi absen</h2></div><div class="card-body"><${LocationFields} vals=${vals} set=${set} fe=${fe} /></div></section>
    <${Fold} icon="clock" title="Jam absen" hint=${vals.clock_in_schedule_only ? `Dibuka ${vals.clock_in_early_minutes} menit sebelum jam kerja` : 'Absen masuk kapan saja'} open=${!!(fe.clock_in_early_minutes || fe.late_tolerance_minutes)}><div class="stack">
      ${sw('clock_in_schedule_only', 'Absen masuk hanya di jam kerja', 'Karyawan tanpa jadwal di hari itu tidak bisa absen')}
      ${vals.clock_in_schedule_only ? num('clock_in_early_minutes', 'Boleh absen lebih awal (menit)', 'Paling lama 60 menit sebelum jam kerja') : null}
      ${num('late_tolerance_minutes', 'Toleransi terlambat (menit)', '0 berarti lewat 1 menit sudah dihitung terlambat')}
      ${sw('attendance_photo_required', 'Wajib foto wajah saat absen', 'Diambil langsung dari kamera')}
    </div><//>
    <section class="card card-pad stack-sm">
      <h2>Jam buka dan tutup toko</h2>
      <dl class="kv"><dt>Jam buka</dt><dd>${outlet().open_time || 'Belum diatur'}</dd><dt>Jam tutup</dt><dd>${outlet().close_time || 'Belum diatur'}</dd>
        <dt>Tutup toko mulai</dt><dd>${outlet().closing_start_time || 'Kapan saja'}</dd><dt>Ganti hari kerja</dt><dd>Pukul ${outlet().day_cutoff}</dd></dl>
      <p class="subtle">Sebelum jam itu, karyawan belum bisa tutup kasir, mengisi laporan tutup toko, atau absen pulang.</p>
      ${session.config?.portal_url ? html`<a class="btn" href=${session.config.portal_url + '/cabang'}>Ubah di Portal › Cabang</a>` : null}
    </section>
    ${changed.length ? html`<div class="sticky-foot"><div class="btn-row" style="display:flex;gap:8px"><${Button} onClick=${() => { setVals({ ...data.values }); setErr(null); }}>Batal<//><${Button} kind="primary" class="grow" onClick=${save}>Simpan aturan<//></div></div>` : null}
  </div>`;
}
