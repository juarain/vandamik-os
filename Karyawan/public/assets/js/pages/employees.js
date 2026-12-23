// Admin: employees — profile, weekly schedule, days off, pay rules.
import { html, useState, useApi, api, toast, can, session, dateOnly, rupiah, todayLocal, outlet } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Field, Input, Textarea, Select, MoneyInput, Switch, Badge, PageHead, Sheet, SearchBox, Segmented, SubNav, Photo, outletLabel, TimeInput, normalizeTime } from '../ui.js';
import { Fold, PhotoPick } from '../kit.js';
import { Avatar, longDate, scheduleText, photoForm, DAYS, PAY_TYPES, ABSENCE_KINDS } from '../hr.js';

const digits = (v) => v.replace(/\D/g, '');

function AddEmployeeSheet({ onClose, onDone }) {
  const { data, error, reload } = useApi('employees/portal-users');
  const [busy, setBusy] = useState(null);
  const add = async (u) => {
    setBusy(u.id);
    try { const e = await api('employees', { method: 'POST', body: { user_id: u.id } }); toast(u.full_name + ' ditambahkan. Sekarang atur jadwalnya.', 'success'); onDone(e); } catch (e) { toast(e.message, 'error'); setBusy(null); }
  };
  const free = (data?.items || []).filter((u) => !u.employee_id);
  return html`<${Sheet} title="Tambah karyawan" onClose=${busy ? null : onClose}>
    <div class="stack">
      ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : free.length === 0 ? html`<${Empty} icon="users" title="Semua akun karyawan sudah terdaftar">
        Orang baru perlu dibuatkan akun dulu di Portal, menu Pengguna.${session.config?.portal_url ? html`<div style="margin-top:12px"><a class="btn btn-primary" href=${session.config.portal_url + '/pengguna'}>Buka Pengguna di Portal</a></div>` : null}<//>` : html`
      <ul class="list card">${free.map((u) => html`<li key=${u.id}><button class="list-item" disabled=${busy !== null} onClick=${() => add(u)}>
        <${Avatar} name=${u.full_name} /><div class="grow"><div class="title">${u.full_name}</div><div class="meta">${u.email}${u.status === 'invited' ? ' · undangan belum dibuka' : ''}</div></div>
        ${busy === u.id ? html`<span class="spinner" />` : html`<${Icon} name="plus" />`}</button></li>`)}</ul>
      <p class="subtle">Tidak ada di daftar? Buat akunnya dulu di Portal, menu Pengguna. Akun Owner dan Admin tidak perlu ditambahkan.</p>`}
    </div>
  <//>`;
}

export function Employees() {
  const [status, setStatus] = useState('active');
  const [search, setSearch] = useState('');
  const [add, setAdd] = useState(false);
  const { data, error, reload } = useApi('employees', { status, search });
  return html`<div class="stack">
    <${PageHead} title="Karyawan" actions=${can('hr.manage') ? html`<${Button} kind="primary" icon="plus" onClick=${() => setAdd(true)}>Tambah<//>` : null} />
    <div class="filters"><${SearchBox} value=${search} onInput=${setSearch} placeholder="Cari nama atau jabatan" />
      <${Select} aria-label="Status karyawan" value=${status} onChange=${setStatus} placeholder="Semua karyawan" options=${[{ value: 'active', label: 'Karyawan aktif' }, { value: 'inactive', label: 'Karyawan nonaktif' }]} /></div>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : data.items.length === 0 ? html`<${Empty} icon="users" title=${search ? 'Tidak ada yang cocok' : 'Belum ada karyawan'} />` : html`
      <ul class="list card">${data.items.map((e) => html`<li key=${e.id}><a class="list-item" href=${'#/karyawan/' + e.id}>
        <${Avatar} name=${e.full_name} photo=${e.photo} />
        <div class="grow"><div class="title">${e.full_name}${e.status === 'inactive' ? html` <${Badge}>Nonaktif<//>` : null}</div>
          <div class="meta">${e.is_manager ? 'Akun pengelola, tidak ikut absen' : [e.position || 'Tanpa jabatan', outletLabel(e.outlet_name)].filter(Boolean).join(' · ') + ' · hari ini ' + scheduleText(e.today)}</div></div>
        <${Icon} name="chevR" class="chev" /></a></li>`)}</ul>`}
    ${add ? html`<${AddEmployeeSheet} onClose=${() => setAdd(false)} onDone=${(e) => { setAdd(false); location.hash = '#/karyawan/' + e.id + '?tab=jadwal'; }} />` : null}
  </div>`;
}

/** Deleting is final for the person, not for their records: those keep the name. */
function DeleteSheet({ e, onClose }) {
  const { data, error, reload } = useApi(`employees/${e.id}/delete-check`);
  const [name, setName] = useState('');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const blocked = data?.blockers.length > 0;
  const same = name.trim().toLowerCase() === e.full_name.trim().toLowerCase();
  const kept = (data?.kept || []).filter((k) => k.count > 0);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api('employees/' + e.id, { method: 'DELETE', body: { confirm_name: name, reason: reason.trim() || null } });
      toast(e.full_name + ' sudah dihapus.', 'success');
      location.hash = '#/karyawan';
    } catch (x) { setErr(x); setBusy(false); }
  };
  return html`<${Sheet} title="Hapus karyawan?" onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="danger" icon="trash" loading=${busy} disabled=${!data || blocked || !same} onClick=${go}>Hapus karyawan<//>`}>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : html`<div class="stack">
      <div class="row"><${Avatar} name=${e.full_name} photo=${e.photo} /><div class="grow"><b>${data.employee.full_name}</b><div class="subtle">${[data.employee.position, data.employee.outlet_name, data.employee.email].filter(Boolean).join(' · ')}</div></div></div>
      ${blocked ? html`<${Alert} kind="danger"><b>Belum bisa dihapus</b><ul class="plain-list">${data.blockers.map((b) => html`<li>${b}</li>`)}</ul><//>` : html`
        <p>Akunnya dihapus, tidak bisa login lagi, dan tidak muncul lagi di daftar karyawan. Ini tidak bisa dibatalkan. Kalau hanya berhenti sementara, pilih <b>nonaktifkan</b> saja.</p>
        ${kept.length ? html`<p class="subtle">Tetap disimpan dengan namanya: ${kept.map((k) => `${k.label.toLowerCase()} (${k.count})`).join(', ')}.</p>` : null}
        ${Number(data.unpaid) > 0 ? html`<${Alert} kind="warning">Masih ada gaji ${rupiah(data.unpaid)} yang belum dibayar. Slipnya tetap ada di menu Penggajian.<//>` : null}
        <${Field} label=${html`Ketik nama <b>${e.full_name}</b> untuk memastikan`} error=${err?.fields?.confirm_name}><${Input} value=${name} onInput=${setName} autocomplete="off" /><//>
        <${Field} label="Alasan (boleh kosong)"><${Input} value=${reason} onInput=${setReason} maxlength="255" placeholder="Misalnya: sudah berhenti bekerja" /><//>`}
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>`}
  <//>`;
}

function ProfileCard({ e, onSaved }) {
  const [f, setF] = useState({ position: e.position || '', phone: e.phone || '', start_date: e.start_date || '', uses_cashier: e.uses_cashier, attendance_required: e.attendance_required, late_tolerance_minutes: e.late_tolerance_minutes ?? '', notes: e.notes || '', outlet_id: e.outlet_id });
  const [del, setDel] = useState(false);
  const [err, setErr] = useState(null);
  const set = (patch) => setF({ ...f, ...patch });
  const save = async () => {
    setErr(null);
    try {
      await api('employees/' + e.id, { method: 'PUT', body: { ...f, outlet_id: Number(f.outlet_id), position: f.position.trim() || null, phone: f.phone.trim() || null, start_date: f.start_date || null, notes: f.notes.trim() || null, late_tolerance_minutes: f.late_tolerance_minutes === '' ? null : Number(f.late_tolerance_minutes) } });
      toast('Data karyawan tersimpan.', 'success');
      await onSaved();
    } catch (x) { setErr(x); }
  };
  const toggleActive = async () => {
    try {
      await api('employees/' + e.id, { method: 'PUT', body: { status: e.status === 'active' ? 'inactive' : 'active' } });
      toast(e.status === 'active' ? 'Karyawan dinonaktifkan.' : 'Karyawan aktif lagi.', 'success');
      await onSaved();
    } catch (x) { toast(x.message, 'error'); }
  };
  const fe = err?.fields || {};
  return html`<div class="stack">
    <div class="card card-pad stack">
      <${PhotoPick} round camera label="Pilih foto profil" empty="user" src=${e.photo ? html`<${Photo} src=${e.photo} class="" alt=${'Foto ' + e.full_name} />` : null}
        upload=${async (file, net) => { await api(`employees/${e.id}/photo`, { method: 'POST', form: photoForm(file), ...net }); toast('Foto profil tersimpan.', 'success'); await onSaved(); }} />
      <div class="grid-2 collapse">
        <${Field} label="Jabatan" error=${fe.position}><${Input} value=${f.position} onInput=${(v) => set({ position: v })} maxlength="80" placeholder="Misalnya: Barista" /><//>
        <${Field} label="Nomor HP" error=${fe.phone}><${Input} value=${f.phone} onInput=${(v) => set({ phone: v })} inputmode="tel" maxlength="32" /><//>
        ${outlet().items.length > 1 && !e.is_manager ? html`<${Field} label="Cabang" hint="Tempat jadwal dan absensinya" error=${fe.outlet_id}><${Select} value=${f.outlet_id} onChange=${(v) => set({ outlet_id: v })} options=${outlet().items.map((o) => ({ value: o.id, label: o.name }))} /><//>` : null}
        <${Field} label="Mulai bekerja" error=${fe.start_date}><${Input} type="date" value=${f.start_date} onInput=${(v) => set({ start_date: v })} /><//>
      </div>
      ${e.is_manager ? null : html`<${Switch} label="Bertugas sebagai kasir" checked=${f.uses_cashier} onChange=${(v) => set({ uses_cashier: v })} />`}
      ${err && !err.fields ? html`<${ErrorBox} error=${err} />` : null}
      <${Button} kind="primary" onClick=${save}>Simpan<//>
    </div>
    <${Fold} icon="settings" title="Pengaturan lain" hint="Wajib absen, toleransi, catatan" open=${!!fe.late_tolerance_minutes}><div class="stack">
      ${e.is_manager ? null : html`<${Switch} label="Wajib absen" hint="Absen masuk jadi syarat buka kasir" checked=${f.attendance_required} onChange=${(v) => set({ attendance_required: v })} />
      <${Field} label="Toleransi terlambat (menit)" hint="Kosongkan untuk ikut aturan umum" error=${fe.late_tolerance_minutes}><${Input} inputmode="numeric" value=${f.late_tolerance_minutes} onInput=${(v) => set({ late_tolerance_minutes: digits(v) })} /><//>`}
      <${Field} label="Catatan (hanya dilihat Admin)"><${Textarea} value=${f.notes} onInput=${(v) => set({ notes: v })} maxlength="500" rows="2" /><//>
      <${Button} onClick=${save}>Simpan pengaturan<//>
    </div><//>
    ${can('hr.manage') && !e.is_manager ? html`<section class="card"><ul class="list">
      <li class="list-item static"><div class="grow"><div class="title">${e.status === 'active' ? 'Nonaktifkan' : 'Aktifkan lagi'}</div><div class="meta">${e.status === 'active' ? 'Tidak bisa absen, tetapi datanya tetap di daftar' : 'Karyawan bisa absen dan dijadwalkan lagi'}</div></div>
        <${Button} size="sm" onClick=${toggleActive}>${e.status === 'active' ? 'Nonaktifkan' : 'Aktifkan'}<//></li>
      <li class="list-item static"><div class="grow"><div class="title">Hapus karyawan</div><div class="meta">Akun dihapus untuk seterusnya, riwayatnya tetap tersimpan</div></div>
        <${Button} size="sm" kind="danger" onClick=${() => setDel(true)}>Hapus<//></li>
    </ul></section>` : null}
    ${del ? html`<${DeleteSheet} e=${e} onClose=${() => setDel(false)} />` : null}
  </div>`;
}

function ScheduleCard({ e, onSaved }) {
  const init = Object.fromEntries((e.schedule || []).map((s) => [s.weekday, s]));
  const [days, setDays] = useState([1, 2, 3, 4, 5, 6, 7].map((w) => (init[w] ? { ...init[w], on: true } : { weekday: w, on: false, start_time: '09:00', end_time: '17:00', opening_duty: true, closing_duty: true })));
  const [err, setErr] = useState(null);
  const set = (i, patch) => setDays(days.map((d, j) => (j === i ? { ...d, ...patch } : d)));
  const first = days.find((d) => d.on);
  const copy = () => setDays(days.map((d) => (d.on ? { ...d, start_time: first.start_time, end_time: first.end_time, opening_duty: first.opening_duty, closing_duty: first.closing_duty } : d)));
  const save = async () => {
    setErr(null);
    try {
      await api(`employees/${e.id}/schedule`, { method: 'PUT', body: { days: days.filter((d) => d.on).map(({ weekday, start_time, end_time, opening_duty, closing_duty }) => ({ weekday, start_time: normalizeTime(start_time) || start_time, end_time: normalizeTime(end_time) || end_time, opening_duty, closing_duty })) } });
      toast('Jadwal tersimpan.', 'success');
      await onSaved();
    } catch (x) { setErr(x); }
  };
  return html`<div class="card">
    <div class="card-head"><h3>Jam kerja mingguan</h3>${days.filter((d) => d.on).length > 1 ? html`<button type="button" class="link" onClick=${copy}>Samakan dengan ${DAYS[first.weekday]}</button>` : null}</div>
    ${days.map((d, i) => html`<div class=${'sched-row' + (d.on ? '' : ' off')} key=${d.weekday}>
      <label class="check"><input type="checkbox" checked=${d.on} onChange=${(ev) => set(i, { on: ev.currentTarget.checked })} />${DAYS[d.weekday]}</label>
      ${d.on ? html`<div class="row" style="gap:6px">
        <${TimeInput} value=${d.start_time} onInput=${(v) => set(i, { start_time: v })} aria-label=${'Jam masuk ' + DAYS[d.weekday]} />
        <span>–</span>
        <${TimeInput} value=${d.end_time} onInput=${(v) => set(i, { end_time: v })} aria-label=${'Jam pulang ' + DAYS[d.weekday]} />
      </div>
      <div class="row-wrap duty" style="gap:4px 14px">
        <label class="check sm"><input type="checkbox" checked=${d.opening_duty} onChange=${(ev) => set(i, { opening_duty: ev.currentTarget.checked })} />Buka toko</label>
        <label class="check sm"><input type="checkbox" checked=${d.closing_duty} onChange=${(ev) => set(i, { closing_duty: ev.currentTarget.checked })} />Tutup toko</label>
      </div>` : html`<span class="subtle">Libur</span>`}
    </div>`)}
    <div class="card-foot stack-sm">
      ${err ? html`<div class="error-line">${err.fields ? Object.values(err.fields)[0] : err.message}</div>` : null}
      <span class="subtle">"Buka toko" dan "Tutup toko" menentukan siapa yang mengisi laporannya. Kalau jam pulang lebih kecil dari jam masuk, kerjanya lewat tengah malam.</span>
      <${Button} kind="primary" onClick=${save}>Simpan jadwal<//>
    </div>
  </div>`;
}

function DayRulesCard({ e, onSaved }) {
  const [sheet, setSheet] = useState(null);
  const [f, setF] = useState({});
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const set = (patch) => setF({ ...f, ...patch });
  const open = (kind) => {
    setF(kind === 'override' ? { work_date: todayLocal(), is_off: false, start_time: '09:00', end_time: '17:00', opening_duty: true, closing_duty: true, note: '' } : { work_date: todayLocal(), kind: 'permit', paid: false, note: '' });
    setErr(null);
    setSheet(kind);
  };
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(`employees/${e.id}/${sheet === 'override' ? 'schedule-overrides' : 'absences'}`, { method: 'POST', body: sheet === 'override' && !f.is_off ? { ...f, start_time: normalizeTime(f.start_time) || f.start_time, end_time: normalizeTime(f.end_time) || f.end_time } : f });
      setSheet(null);
      toast('Tersimpan.', 'success');
      onSaved();
    } catch (x) { setErr(x); } finally { setBusy(false); }
  };
  const del = async (path) => { try { await api(path, { method: 'DELETE' }); await onSaved(); } catch (x) { toast(x.message, 'error'); } };
  const fe = err?.fields || {};
  const none = (e.overrides || []).length + (e.absences || []).length === 0;
  return html`<div class="card">
    <div class="card-head"><h3>Libur, izin, tukar jadwal</h3></div>
    ${none ? null : html`<ul class="list">
      ${(e.overrides || []).map((o) => html`<li class="list-item static" key=${'o' + o.id}><div class="grow"><div class="title">${longDate(o.work_date)}</div>
        <div class="meta">${o.is_off ? 'Libur' : 'Jadwal khusus ' + o.start_time + '–' + o.end_time}${o.note ? ' · ' + o.note : ''}</div></div>
        <${Button} size="sm" kind="ghost" class="btn-icon" icon="trash" aria-label="Hapus" onClick=${() => del(`employees/${e.id}/schedule-overrides/${o.id}`)} /></li>`)}
      ${(e.absences || []).map((a) => html`<li class="list-item static" key=${'a' + a.id}><div class="grow"><div class="title">${longDate(a.work_date)} · ${a.kind_label}</div>
        <div class="meta">${a.paid ? 'Dibayar' : 'Tidak dibayar'}${a.note ? ' · ' + a.note : ''} · dicatat ${a.created_by_name}</div></div>
        <${Button} size="sm" kind="ghost" class="btn-icon" icon="trash" aria-label="Hapus" onClick=${() => del(`employees/${e.id}/absences/${a.id}`)} /></li>`)}
    </ul>`}
    <div class="card-body row-wrap"><${Button} icon="calendar" onClick=${() => open('override')}>Ubah satu hari<//><${Button} icon="edit" onClick=${() => open('absence')}>Catat izin / sakit<//></div>
    ${sheet ? html`<${Sheet} title=${sheet === 'override' ? 'Ubah jadwal satu hari' : 'Catat izin, sakit, atau cuti'} onClose=${busy ? null : () => setSheet(null)}
      footer=${html`<${Button} disabled=${busy} onClick=${() => setSheet(null)}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
      <div class="stack">
        <${Field} label="Tanggal" error=${fe.work_date}><${Input} type="date" value=${f.work_date} onInput=${(v) => set({ work_date: v })} /><//>
        ${sheet === 'override' ? html`
          <${Switch} label="Libur pada tanggal ini" checked=${f.is_off} onChange=${(v) => set({ is_off: v })} />
          ${f.is_off ? null : html`<div class="grid-2"><${Field} label="Jam masuk" error=${fe.start_time}><${TimeInput} value=${f.start_time} onInput=${(v) => set({ start_time: v })} /><//>
            <${Field} label="Jam pulang" error=${fe.end_time}><${TimeInput} value=${f.end_time} onInput=${(v) => set({ end_time: v })} /><//></div>
            <${Switch} label="Tugas buka toko" checked=${f.opening_duty} onChange=${(v) => set({ opening_duty: v })} />
            <${Switch} label="Tugas tutup toko" checked=${f.closing_duty} onChange=${(v) => set({ closing_duty: v })} />`}`
        : html`<${Field} label="Jenis"><${Select} value=${f.kind} onChange=${(v) => set({ kind: v })} options=${Object.entries(ABSENCE_KINDS).map(([value, label]) => ({ value, label }))} /><//>
          <${Switch} label="Tetap dibayar" checked=${f.paid} onChange=${(v) => set({ paid: v })} />`}
        <${Field} label="Catatan (boleh kosong)"><${Input} value=${f.note} onInput=${(v) => set({ note: v })} maxlength="255" /><//>
        ${err && !err.fields ? html`<${ErrorBox} error=${err} />` : null}
      </div>
    <//>` : null}
  </div>`;
}

const round = (v) => String(Math.round(Number(v) || 0));

function ComponentSheet({ e, start, onClose, onDone }) {
  const [c, setC] = useState(start);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const set = (patch) => setC({ ...c, ...patch });
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(`employees/${e.id}/components` + (c.id ? '/' + c.id : ''), { method: c.id ? 'PUT' : 'POST', body: { name: c.name, kind: c.kind, basis: c.basis, amount: c.amount || '0', is_active: c.is_active } });
      toast('Tersimpan.', 'success');
      onDone();
      onClose();
    } catch (x) { setErr(x); setBusy(false); }
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title=${c.id ? 'Ubah' : 'Tunjangan atau potongan baru'} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${Segmented} label="Jenis" value=${c.kind} onChange=${(v) => set({ kind: v })} options=${[{ value: 'allowance', label: 'Tunjangan' }, { value: 'deduction', label: 'Potongan' }]} />
      <${Field} label="Nama" error=${fe.name}><${Input} value=${c.name} onInput=${(v) => set({ name: v })} maxlength="80" placeholder="Misalnya: Uang makan" /><//>
      <${Field} label="Jumlah uang" error=${fe.amount}><${MoneyInput} value=${c.amount} onInput=${(v) => set({ amount: v })} /><//>
      <${Segmented} label="Dihitung" value=${c.basis} onChange=${(v) => set({ basis: v })} options=${[{ value: 'per_period', label: 'Per periode' }, { value: 'per_present_day', label: 'Per hari hadir' }]} />
      ${c.id ? html`<${Switch} label="Aktif" checked=${c.is_active} onChange=${(v) => set({ is_active: v })} />` : null}
      ${err && !err.fields ? html`<${Alert} kind="danger">${err.message}<//>` : null}
    </div>
  <//>`;
}

function PayCard({ e, onSaved }) {
  const p = e.pay;
  const [f, setF] = useState({ ...p, pay_amount: round(p.pay_amount), overtime_rate: round(p.overtime_rate), late_deduction_amount: round(p.late_deduction_amount), absence_deduction_amount: round(p.absence_deduction_amount) });
  const [err, setErr] = useState(null);
  const [comp, setComp] = useState(null);
  const set = (patch) => setF({ ...f, ...patch });
  const save = async () => {
    const { pay_type_label: _label, ...rest } = f;
    setErr(null);
    try {
      await api('employees/' + e.id, { method: 'PUT', body: { ...rest, pay_amount: rest.pay_amount || '0', overtime_rate: rest.overtime_rate || '0', late_deduction_amount: rest.late_deduction_amount || '0', absence_deduction_amount: rest.absence_deduction_amount || '0' } });
      toast('Aturan gaji tersimpan.', 'success');
      await onSaved();
    } catch (x) { setErr(x); if (x.fields) toast(Object.values(x.fields)[0], 'error'); }
  };
  const fe = err?.fields || {};
  const on = f.pay_type !== 'none';
  return html`<div class="stack">
    <div class="card card-pad stack">
      <${Field} label="Gaji dihitung"><${Select} value=${f.pay_type} onChange=${(v) => set({ pay_type: v })} options=${Object.entries(PAY_TYPES).map(([value, label]) => ({ value, label }))} /><//>
      ${on ? html`
        <${Field} label=${{ monthly: 'Gaji pokok per bulan', daily: 'Gaji per hari hadir', hourly: 'Gaji per jam kerja' }[f.pay_type]} error=${fe.pay_amount}><${MoneyInput} value=${f.pay_amount} onInput=${(v) => set({ pay_amount: v })} /><//>
        <div class="grid-2">
          <${Field} label="Dibayar tiap"><${Select} value=${f.pay_period} onChange=${(v) => set({ pay_period: v, period_start_day: 1 })} options=${[{ value: 'monthly', label: 'Bulan' }, { value: 'weekly', label: 'Minggu' }]} /><//>
          ${f.pay_period === 'weekly' ? html`<${Field} label="Mulai hari" error=${fe.period_start_day}><${Select} value=${f.period_start_day} onChange=${(v) => set({ period_start_day: Number(v) })} options=${DAYS.slice(1).map((label, i) => ({ value: i + 1, label }))} /><//>`
            : html`<${Field} label="Mulai tanggal" error=${fe.period_start_day}><${Input} inputmode="numeric" value=${f.period_start_day} onInput=${(v) => set({ period_start_day: digits(v) === '' ? '' : Number(digits(v).slice(0, 2)) })} /><//>`}
        </div>` : null}
      ${err && !err.fields ? html`<${ErrorBox} error=${err} />` : null}
      <${Button} kind="primary" onClick=${save}>Simpan aturan gaji<//>
    </div>
    ${on ? html`<${Fold} icon="clock" title="Lembur dan potongan" hint=${[f.overtime_enabled ? 'Lembur dihitung' : 'Tanpa lembur', f.late_deduction_mode !== 'none' ? 'ada potongan terlambat' : null, Number(f.absence_deduction_amount) ? 'ada potongan tidak hadir' : null].filter(Boolean).join(', ')} open=${!!(fe.overtime_rate || fe.late_deduction_amount || fe.absence_deduction_amount)}><div class="stack">
      <${Switch} label="Hitung lembur" checked=${f.overtime_enabled} onChange=${(v) => set({ overtime_enabled: v })} />
      ${f.overtime_enabled ? html`<div class="grid-2 collapse">
        <${Field} label="Upah lembur per jam" error=${fe.overtime_rate}><${MoneyInput} value=${f.overtime_rate} onInput=${(v) => set({ overtime_rate: v })} /><//>
        <${Field} label="Lembur dihitung setelah lewat (menit)"><${Input} inputmode="numeric" value=${f.overtime_after_minutes} onInput=${(v) => set({ overtime_after_minutes: Number(digits(v)) || 0 })} /><//>
      </div>` : null}
      <${Field} label="Potongan terlambat"><${Select} value=${f.late_deduction_mode} onChange=${(v) => set({ late_deduction_mode: v })} options=${[{ value: 'none', label: 'Tidak ada' }, { value: 'per_minute', label: 'Per menit terlambat' }, { value: 'per_late', label: 'Setiap kali terlambat' }]} /><//>
      ${f.late_deduction_mode !== 'none' ? html`<${Field} label=${f.late_deduction_mode === 'per_minute' ? 'Potongan per menit' : 'Potongan setiap terlambat'} error=${fe.late_deduction_amount}><${MoneyInput} value=${f.late_deduction_amount} onInput=${(v) => set({ late_deduction_amount: v })} /><//>` : null}
      <${Field} label="Potongan per hari tidak hadir" hint="Isi 0 kalau tidak ada. Izin yang dibayar tidak dipotong." error=${fe.absence_deduction_amount}><${MoneyInput} value=${f.absence_deduction_amount} onInput=${(v) => set({ absence_deduction_amount: v })} /><//>
      <${Button} onClick=${save}>Simpan<//>
    </div><//>` : null}
    <section class="card">
      <div class="card-head"><h3>Tunjangan & potongan tetap</h3><${Button} size="sm" icon="plus" onClick=${() => setComp({ name: '', kind: 'allowance', basis: 'per_period', amount: '', is_active: true })}>Tambah<//></div>
      ${(e.components || []).length === 0 ? html`<div class="card-body subtle">Belum ada. Contoh: uang makan per hari hadir.</div>` : html`<ul class="list">${e.components.map((c) => html`<li key=${c.id}><button class="list-item" onClick=${() => setComp({ ...c, amount: round(c.amount) })}>
        <div class="grow"><div class="title">${c.name}${c.is_active ? null : html` <${Badge}>Nonaktif<//>`}</div>
          <div class="meta">${c.kind === 'allowance' ? 'Tunjangan' : 'Potongan'} ${c.basis === 'per_present_day' ? 'per hari hadir' : 'per periode'}</div></div>
        <b class=${'amount' + (c.kind === 'deduction' ? ' minus' : '')}>${c.kind === 'deduction' ? '−' : ''}${rupiah(c.amount)}</b><${Icon} name="chevR" class="chev" /></button></li>`)}</ul>`}
    </section>
    ${comp ? html`<${ComponentSheet} e=${e} start=${comp} onClose=${() => setComp(null)} onDone=${onSaved} />` : null}
  </div>`;
}

export function EmployeeDetail({ params, query }) {
  const { data: e, error, loading, reload } = useApi('employees/' + params.id);
  const tab = query.tab || 'profil';
  const est = useApi(e && tab === 'gaji' && can('payroll.manage') ? `employees/${params.id}/estimate` : null);
  if (loading && !e) return html`<${Loading} rows=${5} />`;
  if (error && !e) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const base = '#/karyawan/' + e.id + '?tab=';
  return html`<div class="stack">
    <${PageHead} back="#/karyawan" title=${e.full_name} subtitle=${e.position || e.email} actions=${e.is_manager ? null : html`<a class="btn btn-sm" href=${'#/absensi?employee_id=' + e.id}><${Icon} name="clock" />Absensi</a>`} />
    ${e.is_manager ? html`<${Alert} kind="info">Ini akun Owner atau Admin. Akun pengelola tidak ikut absen, jadwal, dan tugas harian.<//>` : html`
    <${SubNav} items=${[
      { href: base + 'profil', label: 'Data', on: tab === 'profil' },
      { href: base + 'jadwal', label: 'Jadwal', on: tab === 'jadwal' },
      { href: base + 'gaji', label: 'Gaji', on: tab === 'gaji', hidden: !can('payroll.manage') },
    ]} />`}
    ${tab === 'profil' || e.is_manager ? html`<${ProfileCard} key=${'p' + e.id} e=${e} onSaved=${reload} />` : null}
    ${tab === 'jadwal' && !e.is_manager ? html`<${ScheduleCard} key=${'s' + JSON.stringify(e.schedule)} e=${e} onSaved=${reload} /><${DayRulesCard} e=${e} onSaved=${reload} />` : null}
    ${tab === 'gaji' && e.pay && !e.is_manager ? html`
      ${est.data?.configured ? html`<p class="sum-line">Perkiraan ${dateOnly(est.data.period_start)} – ${dateOnly(est.data.period_end)}: <b>${rupiah(est.data.net)}</b></p>` : null}
      <${PayCard} key=${'g' + JSON.stringify(e.pay)} e=${e} onSaved=${() => { est.reload(); return reload(); }} />` : null}
  </div>`;
}
