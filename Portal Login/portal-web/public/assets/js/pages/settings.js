// Pengaturan Modul, Log Aktivitas, Profil Saya.
import { html, useState, useEffect, useApi, api, toast, errorFields, formatDate, formatDateTime, session, sessionChanged, loadMe, config, signOut } from '../lib.js';
import { Icon, Button, Badge, Field, Input, Select, Alert, Empty, Loading, ErrorBox, Switch, ConfirmSheet, Sheet, ModuleIcon, MODULE_ICONS } from '../ui.js';
import { PhotoPick, Fold, useDraft, DraftNote } from '../kit.js';
import { MODULE_STATUS } from './dashboard.js';
import { USER_STATUS } from './users.js';
import { AUDIT_CATEGORIES, describeAudit } from './audit-text.js';

// ================================================================ modules

const STATUS_HELP = {
  active: 'Tombol “Buka Aplikasi” aktif (wajib ada URL).',
  coming_soon: 'Kartu tampil dengan label Segera Hadir, tanpa tombol.',
  unavailable: 'Kartu tampil dengan label Belum Tersedia, tanpa tombol.',
};
const statusOptions = Object.entries(MODULE_STATUS).map(([v, [l]]) => ({ value: v, label: l }));
const iconOptions = Object.entries(MODULE_ICONS).map(([v, [, l]]) => ({ value: v, label: l }));

export function ModulesPage() {
  const { data, error, loading, reload } = useApi('/v1/admin/modules');
  const caps = session.me.capabilities;
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const urlHint = data.url_allowed_hosts.length ? `Wajib https:// dan memakai domain: ${data.url_allowed_hosts.join(', ')}.` : 'Wajib diawali https:// — contoh: https://pos.domainanda.com';
  return html`<div class="stack">
    <div class="page-head"><div><h1>Pengaturan Modul</h1><p>Ketuk aplikasi untuk mengubah link dan statusnya.</p></div></div>
    ${!data.can_edit ? html`<${Alert} kind="info"><b>Mode lihat saja.</b> Owner belum mengizinkan Admin mengubah pengaturan modul.<//>` : null}
    ${caps.manage_roles ? html`<${AdminToggle} enabled=${data.admin_can_manage_modules} onChanged=${reload} />` : null}
    ${data.items.map((m) => html`<${ModuleEditor} key=${m.key + m.updated_at} module=${m} canEdit=${data.can_edit} canDelete=${data.can_create} urlHint=${urlHint} onSaved=${reload} />`)}
    ${data.can_create ? html`<${AddModule} key=${data.items.length} urlHint=${urlHint} onSaved=${reload} />` : null}
  </div>`;
}

function AdminToggle({ enabled, onChanged }) {
  const change = async (v) => {
    await api('/v1/admin/roles/admin', { method: 'PUT', body: { can_manage_modules: v } });
    toast(v ? 'Admin sekarang boleh mengubah pengaturan modul.' : 'Pengaturan modul kembali khusus Owner.', 'success');
    await onChanged();
  };
  return html`<div class="card card-pad"><${Switch} label="Admin boleh mengubah halaman ini" hint="Menambah atau menghapus modul tetap khusus Owner." checked=${enabled} onChange=${change} /></div>`;
}

function ModuleEditor({ module: m, canEdit, canDelete, urlHint, onSaved }) {
  const [f, setF] = useState({ name: m.name, icon: m.icon, description: m.description, url: m.url || '', status: m.status, sort_order: m.sort_order, notice: m.settings.notice || '', open_in_new_tab: m.settings.open_in_new_tab });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [del, setDel] = useState(false);
  const fields = errorFields(err);
  const [label, tone] = MODULE_STATUS[m.status] || MODULE_STATUS.unavailable;
  const set = (x) => setF({ ...f, ...x });
  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try { await api('/v1/admin/modules/' + m.key, { method: 'PATCH', body: { ...f, url: f.url || null, notice: f.notice || null, sort_order: Number(f.sort_order) || 0 } }); toast('Pengaturan modul disimpan.', 'success'); onSaved(); } catch (e2) { setErr(e2); if (!e2.fields) toast(e2.message, 'error'); }
    setBusy(false);
  };
  return html`<details class="card module-editor">
    <summary class="row" style="padding:16px;cursor:pointer;gap:14px">
      <span class=${'app-icon' + (m.launchable ? ' live' : '')}><${ModuleIcon} icon=${m.icon} /></span>
      <span class="grow" style="min-width:0"><span class="row-wrap" style="gap:6px"><b>${m.name}</b>${m.is_system ? html`<${Badge} plain>Bawaan<//>` : null}</span>
        <span class="subtle ellipsis" style="display:block">${m.url ?? (canEdit ? 'Belum ada URL' : 'URL hanya terlihat oleh pengelola modul')}</span></span>
      <span class="subtle hide-sm">${m.user_count} pengguna diberi akses</span>
      <${Badge} kind=${tone}>${label}<//>
      <${Icon} name="chevD" size="18" class="chev" />
    </summary>
    <form class="stack" style="border-top:1px solid var(--line);padding:16px" onSubmit=${save} novalidate>
      <div class="grid-2 collapse">
        <${Field} label="Nama aplikasi" error=${fields.name}><${Input} value=${f.name} onInput=${(v) => set({ name: v })} disabled=${!canEdit} /><//>
        <${Field} label="Status" hint=${STATUS_HELP[f.status]} error=${fields.status}><${Select} value=${f.status} onChange=${(v) => set({ status: v })} options=${statusOptions} disabled=${!canEdit} /><//>
      </div>
      <${Field} label="URL aplikasi" error=${fields.url} hint=${urlHint}><${Input} type="url" inputmode="url" placeholder="https://pos.domainanda.com" value=${f.url} onInput=${(v) => set({ url: v })} disabled=${!canEdit} invalid=${!!fields.url} /><//>
      <${Fold} title="Tampilan kartu" hint="Ikon, deskripsi, urutan, catatan" open=${!!(fields.description || fields.sort_order || fields.notice)}><div class="stack">
      <div class="grid-2 collapse">
        <${Field} label="Ikon"><${Select} value=${f.icon} onChange=${(v) => set({ icon: v })} options=${iconOptions} disabled=${!canEdit} /><//>
        <${Field} label="Urutan (angka kecil di atas)" error=${fields.sort_order}><${Input} type="number" min="0" max="9999" value=${f.sort_order} onInput=${(v) => set({ sort_order: v })} disabled=${!canEdit} /><//>
      </div>
      <${Field} label="Deskripsi singkat" error=${fields.description}><${Input} value=${f.description} onInput=${(v) => set({ description: v })} disabled=${!canEdit} /><//>
      <${Field} label="Catatan di kartu (opsional)" error=${fields.notice}><${Input} maxlength="160" placeholder="mis. Tersedia mulai Desember" value=${f.notice} onInput=${(v) => set({ notice: v })} disabled=${!canEdit} /><//>
      <label class="check"><input type="checkbox" checked=${f.open_in_new_tab} disabled=${!canEdit} onChange=${(e) => set({ open_in_new_tab: e.currentTarget.checked })} />Buka aplikasi di tab baru</label>
      </div><//>
      ${canEdit ? html`<div class="between" style="border-top:1px solid var(--line);padding-top:14px">
        ${canDelete && !m.is_system ? html`<${Button} kind="danger" onClick=${() => { setDel(true); }}>Hapus Modul<//>` : html`<span />`}
        <${Button} kind="primary" type="submit" loading=${busy}>Simpan Pengaturan<//>
      </div>` : null}
    </form>
    ${del ? html`<${ConfirmSheet} title=${'Hapus ' + m.name + '?'} kind="danger" confirmLabel="Ya, hapus" message="Kartu aplikasi hilang dari dashboard semua pengguna dan hak aksesnya ikut terhapus."
      onClose=${() => setDel(false)} onConfirm=${async () => { await api('/v1/admin/modules/' + m.key, { method: 'DELETE' }); toast('Modul dihapus.', 'success'); onSaved(); }} />` : null}
  </details>`;
}

function AddModule({ urlHint, onSaved }) {
  const [open, setOpen] = useState(false);
  const [f, setF, draft] = useDraft('modul-baru', { key: '', name: '', description: '', icon: 'app', status: 'coming_soon', url: '' });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);
  if (!open) return html`<div><${Button} icon="plus" onClick=${() => { setOpen(true); }}>Tambah Modul<//></div>`;
  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try { await api('/v1/admin/modules', { method: 'POST', body: { ...f, url: f.url || null } }); draft.clear(); toast('Modul baru ditambahkan.', 'success'); onSaved(); } catch (e2) { setErr(e2); if (!e2.fields) toast(e2.message, 'error'); setBusy(false); }
  };
  return html`<form class="card card-pad stack" onSubmit=${save} novalidate>
    <h2 style="font-size:16px">Modul baru</h2>
    <${DraftNote} draft=${draft} />
    <div class="grid-2 collapse">
      <${Field} label="Kode modul" hint="Huruf kecil, angka, atau garis bawah. Tidak bisa diubah nanti." error=${fields.key}><${Input} placeholder="mis. delivery" value=${f.key} onInput=${(v) => setF({ ...f, key: v })} /><//>
      <${Field} label="Nama aplikasi" error=${fields.name}><${Input} placeholder="Van Damik Delivery" value=${f.name} onInput=${(v) => setF({ ...f, name: v })} /><//>
    </div>
    <${Field} label="Deskripsi singkat" error=${fields.description}><${Input} value=${f.description} onInput=${(v) => setF({ ...f, description: v })} /><//>
    <div class="grid-2 collapse">
      <${Field} label="Ikon"><${Select} value=${f.icon} onChange=${(v) => setF({ ...f, icon: v })} options=${iconOptions} /><//>
      <${Field} label="Status" hint=${STATUS_HELP[f.status]}><${Select} value=${f.status} onChange=${(v) => setF({ ...f, status: v })} options=${statusOptions} /><//>
    </div>
    <${Field} label="URL aplikasi (opsional)" hint=${urlHint} error=${fields.url}><${Input} type="url" placeholder="https://…" value=${f.url} onInput=${(v) => setF({ ...f, url: v })} /><//>
    <div class="row" style="justify-content:flex-end"><${Button} kind="ghost" onClick=${() => setOpen(false)} disabled=${busy}>Batal<//><${Button} kind="primary" type="submit" loading=${busy}>Tambah Modul<//></div>
  </form>`;
}

// ================================================================ audit log

export function LogPage({ query }) {
  const [category, setCategory] = useState(query.kategori in AUDIT_CATEGORIES ? query.kategori : '');
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('/v1/admin/audit-logs', { page, per_page: 30, category });
  return html`<div>
    <div class="page-head"><div><h1>Log Aktivitas</h1><p>Catatan login, perubahan pengguna, hak akses, role, dan modul.</p></div></div>
    <div style="margin-bottom:14px"><${Select} value=${category} onChange=${(v) => { setCategory(v); setPage(1); }} aria-label="Jenis aktivitas" options=${[['', 'Semua aktivitas'], ...Object.entries(AUDIT_CATEGORIES)].map(([value, label]) => ({ value, label }))} /></div>
    ${loading && !data ? html`<${Loading} />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0
      ? html`<div class="card"><${Empty} icon="clock" title="Belum ada aktivitas">Aktivitas penting akan tercatat otomatis di sini.<//></div>`
      : html`<ul class="list card">${data.items.map((e) => html`<li class="list-item static"><div class="grow"><div class="title">${describeAudit(e)}</div><div class="meta">${formatDateTime(e.created_at)}${e.ip_address ? ' · IP ' + e.ip_address : ''}</div></div></li>`)}</ul>
      ${data.total_pages > 1 ? html`<nav class="between" style="margin-top:14px">
        ${page > 1 ? html`<${Button} size="sm" icon="chevL" onClick=${() => { setPage(page - 1); }}>Lebih baru<//>` : html`<span />`}
        <span class="subtle">Halaman ${data.page} dari ${data.total_pages}</span>
        ${page < data.total_pages ? html`<${Button} size="sm" onClick=${() => { setPage(page + 1); }}>Lebih lama<//>` : html`<span />`}
      </nav>` : null}`}
  </div>`;
}

// ================================================================ profile

export function ProfilePage() {
  const user = session.me.user;
  const [label, tone] = USER_STATUS[user.status] || USER_STATUS.inactive;
  const [edit, setEdit] = useState(null);
  return html`<div class="stack-lg">
    <div class="page-head"><h1>Profil Saya</h1></div>
    <section class="card card-pad stack"><${PhotoForm} />
      <div class="divider" />
      <div class="between"><div class="grow"><div class="subtle">Nama lengkap</div><b style="overflow-wrap:anywhere">${session.me.user.full_name}</b></div><${Button} size="sm" icon="edit" onClick=${() => { setEdit('name'); }}>Ubah<//></div>
      <div class="between"><div class="grow"><div class="subtle">Password</div><b>••••••••</b></div><${Button} size="sm" icon="lock" onClick=${() => { setEdit('password'); }}>Ganti password<//></div>
    </section>
    <${Fold} title="Informasi akun" hint=${user.email} icon="info">
      <dl class="kv" style="text-align:left">
        <dt>Email</dt><dd style="overflow-wrap:anywhere">${user.email}</dd>
        <dt>Role</dt><dd><${Badge} kind=${user.role.key === 'owner' ? 'brand' : ''} plain>${user.role.name}<//></dd>
        <dt>Status akun</dt><dd><${Badge} kind=${tone}>${label}<//></dd>
        <dt>Jabatan</dt><dd>${user.job_title ?? '—'}</dd>
        <dt>Terdaftar sejak</dt><dd>${formatDate(user.created_at)}</dd>
      </dl>
    <//>
    <${Button} block icon="logout" onClick=${signOut}>Keluar dari akun<//>
    ${edit === 'name' ? html`<${NameSheet} onClose=${() => setEdit(null)} />` : null}
    ${edit === 'password' ? html`<${PasswordSheet} onClose=${() => setEdit(null)} />` : null}
  </div>`;
}

/** The cropped square as a small JPEG data URL (the API accepts at most 45 KB). */
async function avatarData(file) {
  const img = await createImageBitmap(file);
  const canvas = document.createElement('canvas');
  canvas.width = 256;
  canvas.height = 256;
  canvas.getContext('2d').drawImage(img, 0, 0, 256, 256);
  for (const q of [0.88, 0.75, 0.6]) {
    const data = canvas.toDataURL('image/jpeg', q);
    if (data.length < 58000) return data;
  }
  return canvas.toDataURL('image/jpeg', 0.4);
}

function PhotoForm() {
  const [, redraw] = useState(0);
  const upload = async (file) => {
    const image = await avatarData(file);
    try { session.me = await api('/v1/me/avatar', { method: 'POST', body: { image } }); } catch (e) { throw errorFields(e).image ? new Error(errorFields(e).image) : e; }
    sessionChanged();
    redraw((n) => n + 1);
    toast('Foto profil diperbarui.', 'success');
  };
  const remove = async () => {
    session.me = await api('/v1/me/avatar', { method: 'DELETE' });
    sessionChanged();
    redraw((n) => n + 1);
    toast('Foto profil dihapus.', 'success');
  };
  return html`<${PhotoPick} round src=${session.me.user.avatar_url} alt="Foto profil" size=${512} upload=${upload} remove=${remove} empty="user" />`;
}

function NameSheet({ onClose }) {
  const [name, setName] = useState(session.me.user.full_name);
  const [err, setErr] = useState(null);
  const save = async () => {
    setErr(null);
    try { await api('/v1/me', { method: 'PATCH', body: { full_name: name } }); await loadMe(true); sessionChanged(); toast('Nama Anda disimpan.', 'success'); onClose(); } catch (e) { setErr(e); }
  };
  return html`<${Sheet} title="Ubah nama" onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" disabled=${!name.trim()} onClick=${save}>Simpan<//>`}>
    <${Field} label="Nama lengkap" error=${errorFields(err).full_name || (err && !err.fields ? err.message : null)}><${Input} value=${name} onInput=${setName} autocomplete="name" /><//>
  <//>`;
}

function PasswordSheet({ onClose }) {
  const min = config.password_min || 8;
  const [cur, setCur] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  const submit = async (e) => {
    e?.preventDefault?.();
    if (busy) return;
    setError(null);
    if (next.length < min) { setError(`Password baru minimal ${min} karakter.`); return; }
    if (next !== confirm) { setError('Konfirmasi password baru belum sama.'); return; }
    setBusy(true);
    try {
      const r = await api('/v1/me/password', { method: 'POST', body: { current_password: cur, new_password: next } });
      toast(r.other_sessions_ended > 0 ? `Password diganti. ${r.other_sessions_ended} perangkat lain otomatis keluar.` : 'Password diganti.', 'success');
      onClose();
      return;
    } catch (err) {
      const f = errorFields(err);
      setError(f.current_password || f.new_password || err.message || 'Password belum bisa diganti.');
    }
    setBusy(false);
  };
  const pw = (label, value, set, ac) => html`<${Field} label=${label}><input class="input" type="password" maxlength="72" value=${value} onInput=${(e) => set(e.currentTarget.value)} autocomplete=${ac} /><//>`;
  return html`<${Sheet} title="Ganti password" onClose=${busy ? null : onClose} footer=${html`<${Button} onClick=${onClose} disabled=${busy}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!cur || !next || !confirm} onClick=${submit}>Simpan password<//>`}>
    <form class="stack" onSubmit=${submit} novalidate>
      ${error ? html`<${Alert} kind="danger">${error}<//>` : null}
      ${pw('Password saat ini', cur, setCur, 'current-password')}
      ${pw('Password baru', next, setNext, 'new-password')}
      ${pw('Ulangi password baru', confirm, setConfirm, 'new-password')}
      <p class="subtle">Minimal ${min} karakter. Paling mudah: beberapa kata yang Anda ingat. Perangkat lain otomatis keluar.</p>
      <button type="submit" hidden aria-hidden="true" tabindex="-1" />
    </form>
  <//>`;
}
