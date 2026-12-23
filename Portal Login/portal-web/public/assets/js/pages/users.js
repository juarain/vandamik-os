// Manajemen Pengguna: directory, invite, detail. Every change is re-authorized by the API.
import { html, useState, useEffect, useApi, api, navigate, toast, errorFields, formatDate, formatDateTime, formatRelative, session } from '../lib.js';
import { Icon, Button, Badge, Field, Input, Select, Alert, Empty, Loading, ErrorBox, ConfirmSheet, Avatar, ModuleIcon } from '../ui.js';
import { Fold, useDraft, DraftNote } from '../kit.js';
import { MODULE_STATUS } from './dashboard.js';
import { OutletChecks } from './outlets.js';
import { describeAudit } from './audit-text.js';

export const USER_STATUS = { active: ['Aktif', 'success'], invited: ['Menunggu aktivasi', 'warning'], inactive: ['Nonaktif', ''] };
const ROLE_HINT = { owner: 'Akses penuh ke semua aplikasi dan pengaturan.', admin: 'Mengelola Staff dan hak akses aplikasi.', staff: 'Hanya membuka aplikasi yang diberikan.' };

function RoleBadge({ role }) {
  return html`<${Badge} kind=${role.key === 'owner' ? 'brand' : ''} plain>${role.name}<//>`;
}
function StatusBadge({ status }) {
  const [label, tone] = USER_STATUS[status] || USER_STATUS.inactive;
  return html`<${Badge} kind=${tone}>${label}<//>`;
}

// ================================================================ directory

export function UserList({ query }) {
  const [q, setQ] = useState(query.q || '');
  const [role, setRole] = useState(query.role || '');
  const [status, setStatus] = useState(query.status || '');
  const [outlet, setOutlet] = useState('');
  const outlets = useApi('/v1/admin/outlets');
  const many = (outlets.data?.items.length || 0) > 1;
  const [page, setPage] = useState(Number(query.page) || 1);
  const [applied, setApplied] = useState(q);
  const { data, error, loading, reload } = useApi('/v1/admin/users', { page, per_page: 20, q: applied, role, status, outlet });
  const filtered = !!(applied || role || status || outlet);

  return html`<div>
    <div class="page-head"><div class="grow"><h1>Manajemen Pengguna</h1><p>${data ? `${data.total} pengguna terdaftar${filtered ? ' sesuai filter' : ''}.` : ' '}</p></div>
      <a class="btn btn-primary" href="/pengguna/undang"><${Icon} name="plus" />Undang Pengguna</a></div>
    ${query.dibatalkan ? html`<div style="margin-bottom:14px"><${Alert} kind="success"><b>Undangan dibatalkan</b><//></div>` : null}
    ${query.dihapus ? html`<div style="margin-bottom:14px"><${Alert} kind="success"><b>Pengguna dihapus.</b> Akunnya tidak bisa masuk lagi dan riwayatnya tetap tersimpan.<//></div>` : null}
    <form class="user-filters" role="search" onSubmit=${(e) => { e.preventDefault(); setApplied(q.trim()); setPage(1); }}>
      <div class="search"><${Icon} name="search" /><input class="input" type="search" placeholder="Cari nama, email, atau jabatan" value=${q} onInput=${(e) => setQ(e.currentTarget.value)} aria-label="Cari pengguna" /></div>
      <${Select} value=${role} onChange=${(v) => { setRole(v); setPage(1); }} aria-label="Filter role" options=${[{ value: '', label: 'Semua role' }, { value: 'owner', label: 'Owner' }, { value: 'admin', label: 'Admin' }, { value: 'staff', label: 'Staff' }]} />
      <${Select} value=${status} onChange=${(v) => { setStatus(v); setPage(1); }} aria-label="Filter status" options=${[{ value: '', label: 'Semua status' }, { value: 'active', label: 'Aktif' }, { value: 'invited', label: 'Menunggu aktivasi' }, { value: 'inactive', label: 'Nonaktif' }]} />
      ${many ? html`<${Select} value=${outlet} onChange=${(v) => { setOutlet(v); setPage(1); }} aria-label="Filter cabang" options=${[{ value: '', label: 'Semua cabang' }, ...outlets.data.items.map((o) => ({ value: o.id, label: o.name }))]} />` : null}
      <button class="btn" type="submit">Cari</button>
    </form>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0
      ? html`<div class="card"><${Empty} icon="user" title=${filtered ? 'Tidak ada pengguna yang cocok' : 'Belum ada pengguna lain'}>${filtered ? 'Coba kata kunci atau filter lain.' : 'Undang karyawan Anda agar mereka bisa membuka aplikasi yang dibutuhkan.'}<//></div>`
      : html`<ul class="list card">${data.items.map((u) => html`<li><a class="list-item" href=${'/pengguna/' + u.id}>
          <${Avatar} name=${u.full_name} src=${u.avatar_url} />
          <div class="grow">
            <div class="title ellipsis">${u.full_name}</div>
            <div class="meta ellipsis">${u.email}${u.job_title ? ' · ' + u.job_title : ''}</div>
            <div class="row-wrap" style="margin-top:6px;gap:6px"><${RoleBadge} role=${u.role} /><${StatusBadge} status=${u.status} />
              <span class="subtle">${u.full_access ? 'Semua aplikasi' : `${u.module_count} aplikasi`}${many && !u.full_access ? ' · ' + (u.outlets.join(', ') || 'Belum ada cabang') : ''} · ${u.status === 'invited' ? `Diundang ${formatDate(u.created_at)}` : (u.last_seen_at) ? `Aktif ${formatRelative(u.last_seen_at)}` : 'Belum pernah masuk'}</span></div>
          </div>
          <${Icon} name="chevR" class="chev" />
        </a></li>`)}</ul>
        ${data.total_pages > 1 ? html`<nav class="between" style="margin-top:14px" aria-label="Halaman">
          <${Button} size="sm" icon="chevL" disabled=${page <= 1} onClick=${() => setPage(page - 1)}>Sebelumnya<//>
          <span class="subtle">Halaman ${data.page} dari ${data.total_pages}</span>
          <${Button} size="sm" disabled=${page >= data.total_pages} onClick=${() => setPage(page + 1)}>Berikutnya<//>
        </nav>` : null}`}
  </div>`;
}

// ================================================================ invite

export function InviteUser() {
  const roles = useApi('/v1/admin/roles');
  const modules = useApi('/v1/admin/modules');
  const outlets = useApi('/v1/admin/outlets');
  const [f, setF, draft] = useDraft('undang-pengguna', { email: '', full_name: '', job_title: '', role: 'staff', modules: [], outlets: [] });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  if (roles.loading || modules.loading || outlets.loading) return html`<${Loading} />`;
  if (roles.error || modules.error || outlets.error) return html`<${ErrorBox} error=${roles.error || modules.error || outlets.error} />`;
  const branches = outlets.data.items.filter((o) => o.status === 'active');
  const assignable = roles.data.items.filter((r) => r.assignable);
  const selected = assignable.find((r) => r.key === f.role) || assignable[assignable.length - 1];
  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try {
      const r = await api('/v1/admin/users', { method: 'POST', body: { ...f, job_title: f.job_title || null, role: selected?.key, outlets: selected?.full_access ? [] : branches.length === 1 ? [branches[0].id] : f.outlets } });
      draft.clear();
      rememberLink(r, 'invite');
      navigate(`/pengguna/${r.user.id}?baru=invited`);
    } catch (e2) { setErr(e2); setBusy(false); }
  };
  return html`<div>
    <a class="back" href="/pengguna"><${Icon} name="chevL" size="18" class="" />Manajemen Pengguna</a>
    <h1>Undang Pengguna</h1>
    <p class="muted" style="margin:4px 0 16px">Setelah disimpan, Anda mendapat link untuk dikirim lewat WhatsApp.</p>
    ${draft.restoredAt ? html`<div style="margin-bottom:12px"><${DraftNote} draft=${draft} /></div>` : null}
    <form class="card card-pad stack-lg" onSubmit=${submit} novalidate>
      ${err && !Object.keys(fields).length ? html`<${Alert} kind="danger">${err.message}<//>` : null}
      <fieldset class="stack"><legend class="label" style="font-size:16px;margin-bottom:10px">Data pengguna</legend>
        <div class="grid-2 collapse">
          <${Field} label="Email" error=${fields.email} hint="Dipakai untuk masuk."><${Input} type="email" inputmode="email" autocomplete="off" placeholder="nama@usaha.com" value=${f.email} onInput=${(v) => setF({ ...f, email: v })} invalid=${!!fields.email} /><//>
          <${Field} label="Nama lengkap" error=${fields.full_name}><${Input} autocomplete="off" value=${f.full_name} onInput=${(v) => setF({ ...f, full_name: v })} invalid=${!!fields.full_name} /><//>
        </div>
        <${Field} label="Jabatan (opsional)" error=${fields.job_title}><${Input} placeholder="mis. Kasir, Supervisor" value=${f.job_title} onInput=${(v) => setF({ ...f, job_title: v })} /><//>
      </fieldset>
      <fieldset class="stack-sm"><legend class="label" style="font-size:16px">Role</legend>
        <div class="grid-auto">${assignable.map((r) => html`<label class=${'role-option' + (selected?.key === r.key ? ' on' : '')}>
          <span class="row" style="gap:8px"><input type="radio" name="role" checked=${selected?.key === r.key} onChange=${() => setF({ ...f, role: r.key })} /><b>${r.name}</b></span>
          <span class="muted" style="font-size:13.5px;margin-top:4px">${ROLE_HINT[r.key] || r.description || ''}</span></label>`)}</div>
        ${fields.role ? html`<div class="error">${fields.role}</div>` : null}
      </fieldset>
      ${branches.length > 1 && !selected?.full_access ? html`<fieldset class="stack-sm"><legend class="label" style="font-size:16px">Cabang tempat bekerja</legend>
        <${OutletChecks} items=${branches} value=${f.outlets} onChange=${(v) => setF({ ...f, outlets: v })} />
        ${fields.outlets ? html`<div class="error">${fields.outlets}</div>` : null}
      </fieldset>` : null}
      <fieldset class="stack-sm"><legend class="label" style="font-size:16px">Akses aplikasi</legend>
        ${selected?.full_access ? html`<${Alert} kind="info">Owner otomatis mendapat akses penuh ke semua aplikasi.<//>` : html`
          <p class="muted" style="font-size:14px;margin-bottom:8px">Centang aplikasi yang boleh dibuka. Bisa diubah kapan saja.</p>
          <div class="grid-2 collapse">${modules.data.items.map((m) => html`<label class="check module-check" style=${m.grantable ? '' : 'opacity:.55;cursor:not-allowed'} title=${m.grantable ? undefined : 'Anda hanya dapat memberikan aplikasi yang juga Anda miliki.'}>
            <input type="checkbox" disabled=${!m.grantable} checked=${f.modules.includes(m.key)} onChange=${(e) => setF({ ...f, modules: e.currentTarget.checked ? [...f.modules, m.key] : f.modules.filter((k) => k !== m.key) })} />
            <${ModuleIcon} icon=${m.icon} size="20" /><span>${m.name}</span></label>`)}</div>
          ${fields.modules ? html`<div class="error">${fields.modules}</div>` : null}`}
      </fieldset>
      <div class="between" style="border-top:1px solid var(--line);padding-top:16px;flex-wrap:wrap">
        <${Button} kind="primary" size="lg" block type="submit" loading=${busy}>${busy ? 'Membuat undangan…' : 'Buat Undangan'}<//>
      </div>
    </form>
  </div>`;
}

// ================================================================ detail

export function UserDetail({ params, query }) {
  const { data, error, loading, reload } = useApi('/v1/admin/users/' + params.id);
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<a class="back" href="/pengguna"><${Icon} name="chevL" size="18" class="" />Manajemen Pengguna</a><${ErrorBox} error=${error} onRetry=${reload} />`;
  const { user, manageable, is_self: isSelf } = data;
  return html`<div class="stack-lg">
    <a class="back" href="/pengguna"><${Icon} name="chevL" size="18" class="" />Manajemen Pengguna</a>
    ${shownLink && shownLink.userId === user.id ? html`<${LinkCard} info=${shownLink} user=${user} />` : query.baru === 'invited' ? html`<${Alert} kind="info"><b>Undangan dibuat.</b> Link aktivasi hanya ditampilkan sekali. Jika belum terkirim, buat link baru di bagian Status Akun.<//>` : null}
    <div class="card card-pad row" style="flex-wrap:wrap;gap:16px">
      <${Avatar} name=${user.full_name} src=${user.avatar_url} size="64" />
      <div class="grow"><h1 class="ellipsis" style="font-size:22px">${user.full_name}</h1><p class="muted ellipsis">${user.email}</p>
        <div class="row-wrap" style="margin-top:8px;gap:6px"><${RoleBadge} role=${user.role} /><${StatusBadge} status=${user.status} />${user.job_title ? html`<${Badge} plain>${user.job_title}<//>` : null}</div></div>
      <dl class="kv" style="min-width:220px"><dt>Dibuat</dt><dd>${formatDate(user.created_at)}</dd><dt>Login terakhir</dt><dd>${user.last_login_at ? formatDateTime(user.last_login_at) : 'Belum pernah'}</dd></dl>
    </div>
    ${isSelf ? html`<${Alert} kind="info"><b>Ini akun Anda.</b> Demi keamanan, role, status, dan hak akses akun sendiri tidak dapat diubah. Ubah nama dan foto di halaman <a href="/profil">Profil Saya</a>.<//>` : null}
    ${!isSelf && !manageable ? html`<${Alert} kind="info"><b>Hanya dapat dilihat.</b> Pengguna ini memiliki role setara atau lebih tinggi dari Anda, sehingga hanya Owner yang dapat mengubahnya.<//>` : null}
    <section class="card card-pad stack"><h2 style="font-size:17px">Aplikasi yang boleh dibuka</h2>
      <${PermissionEditor} user=${user} permissions=${data.permissions} canEdit=${manageable} onSaved=${reload} />
    </section>
    ${manageable && !user.full_access && data.outlets.length > 1 ? html`<section class="card card-pad stack"><h2 style="font-size:17px">Cabang tempat bekerja</h2><${OutletForm} user=${user} outlets=${data.outlets} onSaved=${reload} /></section>` : null}
    ${manageable ? html`<div class="stack">
      <${Fold} title="Status akun dan login" hint="Reset password, keluarkan, nonaktifkan, hapus" icon="lock" open=${user.status !== 'active'}><${StatusActions} user=${user} login=${data.login} onChanged=${reload} /><//>
      <${Fold} title="Nama dan jabatan" hint=${user.job_title || 'Jabatan belum diisi'} icon="edit"><${ProfileForm} user=${user} onSaved=${reload} /><//>
      <${Fold} title="Role" hint=${user.role.name} icon="shield"><${RoleForm} user=${user} roles=${data.assignable_roles} onSaved=${reload} /><//>
    </div>` : null}
    <${Fold} title="Aktivitas terakhir" hint=${data.activity.length ? data.activity.length + ' catatan' : 'Belum ada'} icon="clock">
      ${data.activity.length === 0 ? html`<p class="muted">Belum ada aktivitas.</p>` : html`<ul class="list">${data.activity.map((a) => html`<li class="between" style="padding:10px 0;gap:12px;flex-wrap:wrap"><span style="font-size:14px">${describeAudit(a)}</span><span class="subtle">${formatDateTime(a.created_at)}</span></li>`)}</ul>`}
    <//>
  </div>`;
}

function PermissionEditor({ user, permissions, canEdit, onSaved }) {
  const initial = Object.fromEntries(permissions.map((p) => [p.key, p.granted]));
  const [granted, setGranted] = useState(initial);
  const [busy, setBusy] = useState(false);
  useEffect(() => setGranted(initial), [JSON.stringify(initial)]);
  if (user.full_access) return html`<${Alert} kind="info"><b>Akses penuh.</b> Owner selalu bisa membuka semua aplikasi. Akses Owner tidak dapat dikurangi lewat pengaturan per aplikasi.<//>`;
  const changed = permissions.some((p) => granted[p.key] !== p.granted);
  const save = async () => {
    setBusy(true);
    try {
      await api(`/v1/admin/users/${user.id}/permissions`, { method: 'PUT', body: { modules: Object.keys(granted).filter((k) => granted[k]) } });
      toast('Hak akses disimpan dan langsung berlaku.', 'success');
      onSaved();
    } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  return html`<div class="stack">
    <ul class="list" style="border:1px solid var(--line);border-radius:12px">${permissions.map((p) => {
      const on = granted[p.key];
      const [label, tone] = MODULE_STATUS[p.status] || MODULE_STATUS.unavailable;
      return html`<li class="between" style="padding:10px 14px;gap:12px">
        <span class="row" style="gap:10px"><span class="subtle"><${ModuleIcon} icon=${p.icon} size="20" /></span><span><b style="font-weight:650">${p.name}</b>${p.status !== 'active' ? html`<div><${Badge} kind=${tone} plain>${label}<//></div>` : null}</span></span>
        <span class="row" style="gap:10px"><span class="hide-sm" style=${'font-size:14px;' + (on ? 'color:var(--success);font-weight:700' : 'color:var(--ink-subtle)')}>${on ? 'Bisa akses' : 'Tidak'}</span>
          <span class="switch"><input type="checkbox" aria-label=${'Akses ' + p.name} checked=${on} disabled=${!canEdit || !p.editable || busy} onChange=${(e) => setGranted({ ...granted, [p.key]: e.currentTarget.checked })} /><span /></span></span>
      </li>`;
    })}</ul>
    ${canEdit ? html`<div class="between" style="flex-wrap:wrap"><p class="subtle"><${Icon} name="shield" size="16" /> Perubahan berlaku pada permintaan berikutnya pengguna.</p>
      <div class="row">${changed ? html`<${Button} kind="ghost" onClick=${() => setGranted(initial)} disabled=${busy}>Batal<//>` : null}<${Button} kind="primary" loading=${busy} disabled=${!changed} onClick=${save}>Simpan Hak Akses<//></div></div>`
      : html`<p class="subtle">Anda hanya dapat melihat hak akses pengguna ini.</p>`}
  </div>`;
}

function OutletForm({ user, outlets, onSaved }) {
  const initial = outlets.filter((o) => o.granted).map((o) => o.id);
  const [value, setValue] = useState(initial);
  useEffect(() => setValue(initial), [JSON.stringify(initial)]);
  const changed = [...value].sort().join() !== [...initial].sort().join();
  const save = async () => {
    await api(`/v1/admin/users/${user.id}/outlets`, { method: 'PUT', body: { outlets: value.filter((id) => outlets.find((o) => o.id === id)?.editable) } });
    toast('Cabang disimpan dan langsung berlaku.', 'success');
    onSaved();
  };
  return html`<div class="stack"><${OutletChecks} items=${outlets} value=${value} onChange=${setValue} />
    <div class="row" style="justify-content:flex-end"><${Button} kind="primary" disabled=${!changed} onClick=${save}>Simpan Cabang<//></div></div>`;
}

function ProfileForm({ user, onSaved }) {
  const [name, setName] = useState(user.full_name);
  const [job, setJob] = useState(user.job_title || '');
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try { await api('/v1/admin/users/' + user.id, { method: 'PATCH', body: { full_name: name, job_title: job || null } }); toast('Profil pengguna disimpan.', 'success'); onSaved(); } catch (e2) { setErr(e2); if (!e2.fields) toast(e2.message, 'error'); }
    setBusy(false);
  };
  return html`<form class="stack" onSubmit=${save} novalidate>
    <${Field} label="Nama lengkap" error=${fields.full_name}><${Input} value=${name} onInput=${setName} invalid=${!!fields.full_name} /><//>
    <${Field} label="Jabatan (opsional)" error=${fields.job_title}><${Input} value=${job} onInput=${setJob} /><//>
    <div><${Button} type="submit" loading=${busy}>Simpan Profil<//></div>
  </form>`;
}

function RoleForm({ user, roles, onSaved }) {
  const [role, setRole] = useState(user.role.key);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try { await api(`/v1/admin/users/${user.id}/role`, { method: 'PUT', body: { role } }); toast('Role diperbarui.', 'success'); onSaved(); } catch (e2) { setErr(e2); toast(e2.message, 'error'); }
    setBusy(false);
  };
  return html`<form class="stack" onSubmit=${save}>
    <${Field} label="Role" error=${errorFields(err).role}><${Select} value=${role} onChange=${setRole} options=${roles.map((r) => ({ value: r.key, label: r.name }))} /><//>
    <div><${Button} type="submit" loading=${busy}>Ubah Role<//></div>
  </form>`;
}

// The last link created on this page view (activation or reset). Links are only shown right after
// they are made; the server keeps just a fingerprint, so an old link can never be shown again.
let shownLink = null;
function rememberLink(r, kind) {
  const link = kind === 'reset' ? r.reset_link : r.invite_link;
  shownLink = link ? { userId: r.user.id, kind, link, emailSent: !!r.email_sent, expiresAt: r.link_expires_at } : null;
}

function LinkCard({ info, user }) {
  const reset = info.kind === 'reset';
  const until = info.expiresAt ? formatDateTime(info.expiresAt) : '';
  const message = reset
    ? `Halo ${user.full_name}, ini link untuk membuat password baru akun Van Damik OS Anda (berlaku sampai ${until}, sekali pakai):\n${info.link}`
    : `Halo ${user.full_name}, Anda diundang ke Van Damik OS. Buka link ini untuk membuat password Anda (berlaku sampai ${until}, sekali pakai):\n${info.link}`;
  const copy = async () => {
    try { await navigator.clipboard.writeText(info.link); toast('Link disalin.', 'success'); } catch {
      const el = document.getElementById('share-link');
      el?.select();
      toast('Tekan dan tahan link untuk menyalin.', 'info');
    }
  };
  return html`<section class="card card-pad stack" style="border-color:var(--success)">
    <div><h2 style="font-size:17px">${reset ? 'Link reset password siap' : 'Undangan dibuat'}</h2>
      <p class="muted" style="font-size:14px;margin-top:2px">${info.emailSent ? `Link juga sudah dikirim ke email ${user.email}.` : 'Email belum terkirim — kirim link ini lewat WhatsApp.'} Link berlaku sampai ${until} dan hanya bisa dipakai sekali.</p></div>
    <input id="share-link" class="input" readonly value=${info.link} onFocus=${(e) => e.currentTarget.select()} aria-label="Link untuk pengguna" />
    <div class="row-wrap">
      <${Button} kind="primary" icon="copy" onClick=${copy}>Salin Link<//>
      <a class="btn" href=${'https://wa.me/?text=' + encodeURIComponent(message)} target="_blank" rel="noopener noreferrer">Kirim via WhatsApp</a>
    </div>
    <p class="subtle">Link ini hanya tampil sekarang. Jika hilang, buat link baru di bagian Status Akun & Login.</p>
  </section>`;
}

const STATUS_MESSAGES = {
  deactivate: 'Pengguna dinonaktifkan dan langsung keluar dari semua perangkat.',
  reactivate: 'Pengguna diaktifkan kembali.',
  'resend-invitation': 'Link aktivasi baru dibuat. Link lama tidak berlaku lagi.',
  'password-reset': 'Link reset password dibuat.',
  'sign-out': 'Pengguna dikeluarkan dari semua perangkat.',
};

function StatusActions({ user, login, onChanged }) {
  const [confirm, setConfirm] = useState(null);
  // Returns a promise: the button that was pressed shows its own spinner until the server answered.
  const run = async (change) => {
    const r = await api(`/v1/admin/users/${user.id}/${change}`, { method: 'POST' });
    if (r.invite_link) rememberLink(r, 'invite');
    if (r.reset_link) rememberLink(r, 'reset');
    if (r.warning) toast(r.warning, 'error'); else toast(STATUS_MESSAGES[change], 'success');
    onChanged();
    if (r.invite_link || r.reset_link) window.scrollTo(0, 0);
  };
  const cancel = async () => {
    await api('/v1/admin/users/' + user.id, { method: 'DELETE' });
    navigate('/pengguna?dibatalkan=1');
  };
  const remove = async () => {
    await api('/v1/admin/users/' + user.id, { method: 'DELETE' });
    navigate('/pengguna?dihapus=1');
  };
  const row = (text, actions) => html`<div class="between" style="flex-wrap:wrap;gap:12px"><p class="muted" style="font-size:14px;flex:1;min-width:14rem">${text}</p><div class="row-wrap">${actions}</div></div>`;
  return html`<div class="stack">
    ${login?.locked_until && new Date(login.locked_until) > new Date() ? html`<${Alert} kind="warning"><b>Akun dikunci sementara</b> sampai ${formatDateTime(login.locked_until)} karena terlalu banyak salah password. Buat link reset password bila pengguna lupa password.<//>` : null}
    ${user.status === 'active' ? html`
      ${row(`Login: ${login?.active_sessions ? login.active_sessions + ' perangkat sedang masuk' : 'tidak ada perangkat yang sedang masuk'}. Lupa password? Buat link reset dan kirim ke pengguna.`, html`
        <${Button} onClick=${() => run('password-reset')}>Buat Link Reset Password<//>
        ${login?.active_sessions ? html`<${Button} kind="ghost" onClick=${() => setConfirm('sign-out')}>Keluarkan dari Semua Perangkat<//>` : null}`)}
      ${row('Pengguna aktif dapat masuk dan membuka aplikasi yang diizinkan.', html`<${Button} kind="danger" onClick=${() => setConfirm('deactivate')}>Nonaktifkan Pengguna<//>`)}` : null}
    ${user.status === 'inactive' ? row('Pengguna ini tidak dapat masuk ke Van Damik OS.', html`<${Button} kind="primary" onClick=${() => run('reactivate')}>Aktifkan Kembali<//>`) : null}
    ${user.status !== 'invited' ? row('Hapus bila orang ini sudah tidak bekerja lagi. Akunnya hilang, riwayat transaksi dan absensinya tetap tersimpan.', html`<${Button} kind="danger" onClick=${() => setConfirm('delete')}>Hapus Pengguna<//>`) : null}
    ${user.status === 'invited' ? row(login?.invitation_expires_at ? `Belum aktivasi. Link aktivasi berlaku sampai ${formatDateTime(login.invitation_expires_at)}.` : 'Belum aktivasi dan link aktivasi sudah kedaluwarsa. Buat link baru.', html`
      <${Button} onClick=${() => run('resend-invitation')}>Buat Link Aktivasi Baru<//><${Button} kind="danger" onClick=${() => setConfirm('cancel')}>Batalkan<//>`) : null}
    ${confirm === 'deactivate' ? html`<${ConfirmSheet} title=${'Nonaktifkan ' + user.full_name + '?'} kind="danger" confirmLabel="Ya, nonaktifkan" onClose=${() => setConfirm(null)}
      message="Pengguna langsung keluar dari Portal, POS, dan Inventory di semua perangkat, dan tidak bisa masuk lagi sampai diaktifkan kembali. Riwayatnya tetap tersimpan." onConfirm=${() => run('deactivate')} />` : null}
    ${confirm === 'delete' ? html`<${ConfirmSheet} title=${'Hapus ' + user.full_name + '?'} kind="danger" confirmLabel="Ya, hapus" onClose=${() => setConfirm(null)}
      message=${html`<b>${user.full_name}</b> (${user.email}${user.job_title ? ', ' + user.job_title : ''}) tidak akan muncul lagi di daftar dan tidak bisa masuk lagi. Ini tidak bisa dibatalkan. Kalau hanya sementara, pakai Nonaktifkan.`} onConfirm=${remove} />` : null}
    ${confirm === 'sign-out' ? html`<${ConfirmSheet} title="Keluarkan dari semua perangkat?" confirmLabel="Ya, keluarkan" onClose=${() => setConfirm(null)}
      message=${`${user.full_name} harus masuk lagi di setiap perangkat. Gunakan ini bila HP hilang atau dipakai orang lain. Password tidak berubah.`} onConfirm=${() => run('sign-out')} />` : null}
    ${confirm === 'cancel' ? html`<${ConfirmSheet} title="Batalkan undangan?" kind="danger" confirmLabel="Ya, batalkan" onClose=${() => setConfirm(null)}
      message=${`Link undangan untuk ${user.full_name} tidak akan berlaku lagi dan data undangan dihapus.`} onConfirm=${cancel} />` : null}
  </div>`;
}

export { session };
